<?php
declare(strict_types=1);
require __DIR__.'/../src/bootstrap.php';

use DizTudo\App;
use DizTudo\Application\Config;
use DizTudo\Domain\RegrasRadar;
use DizTudo\Infra\Radar\AcervoRadar;
use DizTudo\Infra\Radar\Inlabs;

$paths=array_slice($argv,1);
$dry=in_array('--dry-run',$paths,true);
$paths=array_values(array_filter($paths,fn($s)=>$s!=='--dry-run'));
if(!$paths){fwrite(STDERR,"Uso: php bin/radar-inlabs.php [--dry-run] arquivo.zip [arquivo.xml ...]\n");exit(1);}
$exec=null;$db=null;$n=0;$falhas=0;
try {
    if(!$dry){
        $lock=fopen(sys_get_temp_dir().'/diztudo-radar-'.hash('sha256',__DIR__).'.lock','c');
        if(!$lock||!flock($lock,LOCK_EX|LOCK_NB)) throw new RuntimeException('Outra coleta em execução');
        $cfg=Config::carregar(__DIR__.'/../config/config.php');
    if ($cfg->get('radar.habilitado', false) !== true) throw new RuntimeException('Radar desativado neste ambiente. Homologue antes de executar a coleta ou importação.');
        $db=App::conectar($cfg);$s3=AcervoRadar::abrir($cfg);
        $exec=$db->one("insert into radar.execucoes(fonte) values ('INLABS') returning id")['id'];
    }
    foreach($paths as $path) foreach(Inlabs::arquivos($path) as $nome=>$xml){
        try {
            $a=Inlabs::artigo($xml);
            if(!$a) continue;
            $sha=hash('sha256',$xml);
            $cargos=RegrasRadar::cargos($a['texto']);
            if($dry){echo json_encode($a+['sha256'=>$sha,'cargos'=>$cargos],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR).PHP_EOL;$n++;continue;}
            // Não unificar atos distintos sem identificador inequívoco do certame.
            $id=$a['id'];$chave='INLABS:'.$id;
            $url='https://inlabs.in.gov.br/';
            $cert=$db->one('insert into radar.certames(chave,orgao,titulo) values (?,?,?) on conflict(chave) do update set atualizado_em=now() returning id',[$chave,$a['orgao'],$a['titulo']])['id'];
            $ato=$db->one('insert into radar.atos(certame_id,fonte,identificador,versao,tipo,titulo,publicado_em,url,conteudo) values (?,?,?,?,?,?,?,?,cast(? as jsonb)) on conflict(fonte,identificador,versao) do update set coletado_em=now() returning id',[$cert,'INLABS',$id,$sha,$a['tipo'],$a['titulo'],$a['data'],$url,json_encode($a+['arquivo'=>$nome],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)])['id'];
            // URL do portal de origem; arquivo e ID exatos ficam nos metadados do ato.
            $ref=$url;
            $did=$db->one('insert into radar.documentos(ato_id,url,nome,tipo) values (?,?,?,?) on conflict(ato_id,url) do update set nome=excluded.nome returning id',[$ato,$ref,$nome,'XML INLabs'])['id'];
            try {
                $obj="radar/sha256/$sha.xml";
                if(!$s3->existe($obj)) $s3->guardar($obj,$xml);
                if(!hash_equals($sha,hash('sha256',$s3->ler($obj)))) throw new RuntimeException('Objeto XML não confere');
                $db->transaction(function()use($db,$did,$sha,$obj,$xml){
                    $db->execute('insert into radar.versoes_documentais(documento_id,sha256,objeto,bytes) values (?,?,?,?) on conflict do nothing',[$did,$sha,$obj,strlen($xml)]);
                    $db->execute("update radar.documentos set estado='armazenado',sha256=?,objeto=?,bytes=?,coletado_em=now(),erro=null where id=?",[$sha,$obj,strlen($xml),$did]);
                });
                foreach($cargos as $c){
                    $k=hash('sha256',json_encode([$ato,$did,$c],JSON_THROW_ON_ERROR));
                    $db->execute('insert into radar.cargos(ato_id,documento_id,cargo,evidencia,confiabilidade,chave) values (?,?,?,?,?,?) on conflict do nothing',[$ato,$did,$c['cargo'],$c['evidencia'],$c['confiabilidade'],$k]);
                }
                $n++;
            }catch(Throwable $e){
                $db->execute("update radar.documentos set estado=case when estado='armazenado' then estado else 'falha' end,erro=? where id=?",[mb_substr($e->getMessage(),0,500),$did]);
                throw $e;
            }
        }catch(Throwable $e){$falhas++;fwrite(STDERR,$nome.': '.$e->getMessage().PHP_EOL);}
    }
    if($db)$db->execute("update radar.execucoes set fim=now(),estado=?,atos=?,erro=? where id=?",[$falhas?'parcial':'concluida',$n,$falhas?"$falhas falhas":null,$exec]);
}catch(Throwable $e){
    if($db&&$exec)$db->execute("update radar.execucoes set fim=now(),estado='falha',atos=?,erro=? where id=?",[$n,mb_substr($e->getMessage(),0,500),$exec]);
    fwrite(STDERR,$e->getMessage().PHP_EOL);exit(1);
}
fwrite(STDERR,"Atos: $n; falhas: $falhas\n");exit($falhas?2:0);
