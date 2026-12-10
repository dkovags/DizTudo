<?php
declare(strict_types=1);
require __DIR__.'/../src/bootstrap.php';
use DizTudo\App;
use DizTudo\Application\Config;
use DizTudo\Infra\Radar\AcervoRadar;

$args=array_slice($argv,1);
$dry=in_array('--dry-run',$args,true);
$args=array_values(array_filter($args,fn($v)=>$v!=='--dry-run'));
if(count($args)!==2){fwrite(STDERR,"Uso: php bin/radar-mgi.php [--dry-run] arquivo.xlsx URL_OFICIAL_XLSX\n");exit(1);}
[$path,$url]=$args;
$exec=null;$db=null;$n=0;
try{
    $u=parse_url($url);
    if(($u['scheme']??'')!=='https'||($u['host']??'')!=='www.gov.br'||isset($u['user'])||isset($u['pass'])||isset($u['port'])||!preg_match('~^/(gestao|servidor)/pt-br/.*\.xlsx(?:/.*)?$~i',$u['path']??'')) throw new RuntimeException('Informe a URL oficial da planilha MGI');
    if(!is_file($path)||filesize($path)>30*1024*1024) throw new RuntimeException('Arquivo inválido ou excede limite');
    $raw=file_get_contents($path);
    if($raw===false) throw new RuntimeException('Arquivo ilegível');
    $sha=hash('sha256',$raw);
    $proc=proc_open(['python3',__DIR__.'/radar_mgi.py',$path],[0=>['pipe','r'],1=>['pipe','w'],2=>['file','php://stderr','a']],$pipes);
    if(!is_resource($proc)) throw new RuntimeException('Python indisponível');
    fclose($pipes[0]);$out=stream_get_contents($pipes[1],20*1024*1024+1);fclose($pipes[1]);
    if(proc_close($proc)!==0||$out===false||strlen($out)>20*1024*1024) throw new RuntimeException('Falha de leitura XLSX');
    $parsed=json_decode($out,true,512,JSON_THROW_ON_ERROR);
    if(!hash_equals($sha,$parsed['sha256'])) throw new RuntimeException('Arquivo alterado durante leitura');
    if($dry){echo $out;exit(0);}
    if(!$parsed['linhas']) throw new RuntimeException('Nenhuma autorização reconhecida; revisar layout antes da importação');
    $lock=fopen(sys_get_temp_dir().'/diztudo-radar-'.hash('sha256',__DIR__).'.lock','c');
    if(!$lock||!flock($lock,LOCK_EX|LOCK_NB)) throw new RuntimeException('Outra coleta em execução');
    $cfg=Config::carregar(__DIR__.'/../config/config.php');
    if ($cfg->get('radar.habilitado', false) !== true) throw new RuntimeException('Radar desativado neste ambiente. Homologue antes de executar a coleta ou importação.');
    $db=App::conectar($cfg);$s3=AcervoRadar::abrir($cfg);
    $exec=$db->one("insert into radar.execucoes(fonte) values ('MGI') returning id")['id'];
    $obj="radar/sha256/$sha.xlsx";
    if(!$s3->existe($obj))$s3->guardar($obj,$raw);
    if(!hash_equals($sha,hash('sha256',$s3->ler($obj))))throw new RuntimeException('Objeto XLSX não confere');
    $groups=[];
    foreach($parsed['linhas'] as $r){
        // Identidade estável compatível com a reconstrução no schema radar.
        // O ano deve vir da aba oficial; nunca inferir o ano pela data da coleta.
        if(!preg_match('/\b(20\d{2})\b/',(string)($r['aba']??''),$ano)) throw new RuntimeException('Ano da aba MGI não identificado; requer curadoria');
        $h=$db->one("select encode(sha256(convert_to(jsonb_build_array(cast(? as text),cast(? as text))::text,'UTF8')),'hex') as h",[$r['orgao'],$r['ato']])['h'];
        $id='MGI:'.$ano[1].':'.$h;
        $groups[$id][]=$r;
    }
    foreach($groups as $id=>$rows){
        $r=$rows[0];$chave=$id;
        $cert=$db->one('insert into radar.certames(chave,orgao,esfera,titulo) values (?,?,?,?) on conflict(chave) do update set atualizado_em=now() returning id',[$chave,$r['orgao'],'F','Autorização de concurso — '.$r['orgao']])['id'];
        $payload=json_encode(['sha256_planilha'=>$sha,'linhas'=>$rows],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        $ato=$db->one('insert into radar.atos(certame_id,fonte,identificador,versao,tipo,titulo,publicado_em,url,conteudo) values (?,?,?,?,?,?,?,?,cast(? as jsonb)) on conflict(fonte,identificador,versao) do update set coletado_em=now() returning id',[$cert,'MGI',$id,hash('sha256',$sha.$id),'autorizacao_mgi',$r['ato'],$r['data'],$url,$payload])['id'];
        $did=$db->one('insert into radar.documentos(ato_id,url,nome,tipo) values (?,?,?,?) on conflict(ato_id,url) do update set nome=excluded.nome returning id',[$ato,$url,basename($path),'Planilha MGI XLSX'])['id'];
        $db->transaction(function()use($db,$did,$sha,$obj,$raw,$ato,$rows,$id){
            $db->execute('insert into radar.versoes_documentais(documento_id,sha256,objeto,bytes) values (?,?,?,?) on conflict do nothing',[$did,$sha,$obj,strlen($raw)]);
            $db->execute("update radar.documentos set estado='armazenado',sha256=?,objeto=?,bytes=?,coletado_em=now(),erro=null where id=?",[$sha,$obj,strlen($raw),$did]);
            foreach($rows as $r){
                $ev=json_encode($r,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
                $k=$db->one("select encode(sha256(convert_to(jsonb_build_array(cast(? as text),cast(? as text),cast(? as text),cast(? as text),cast(? as text),cast(? as text))::text,'UTF8')),'hex') as h",[$id,$r['cargo'],$r['escolaridade'],$r['vagas']??null,$r['vagas_conjunto']??null,$r['cargos_conjunto']??null])['h'];
                // A origem declarada pelo operador ainda requer conferência da planilha oficial.
                $db->execute('insert into radar.cargos(ato_id,documento_id,cargo,escolaridade,vagas,evidencia,confiabilidade,chave) values (?,?,?,?,?,?,?,?) on conflict do nothing',[$ato,$did,$r['cargo'],$r['escolaridade'],$r['vagas'],$ev,'a_validar',$k]);
            }
        });
        $n++;
    }
    $db->execute("update radar.execucoes set fim=now(),estado=?,atos=?,erro=? where id=?",[$parsed['ignoradas']?'parcial':'concluida',$n,$parsed['ignoradas']?count($parsed['ignoradas']).' linhas a revisar':null,$exec]);
    echo "Atos importados: $n; linhas: ".count($parsed['linhas']).PHP_EOL;
}catch(Throwable $e){
    if($db&&$exec)$db->execute("update radar.execucoes set fim=now(),estado='falha',atos=?,erro=? where id=?",[$n,mb_substr($e->getMessage(),0,500),$exec]);
    fwrite(STDERR,$e->getMessage().PHP_EOL);exit(1);
}
