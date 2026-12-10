<?php
declare(strict_types=1);
// Ingestão do artefato nacional previamente extraído em diretório local confiável.
// Não publica arquivos nem altera registros sem correspondência exata de ato e URL.
require __DIR__.'/../src/bootstrap.php';
use DizTudo\App;
use DizTudo\Application\Config;
use DizTudo\Infra\Radar\AcervoRadar;

$dir=$argv[1]??'';
$dry=in_array('--dry-run',$argv,true);
if($dir===''||!is_dir($dir)||!is_file($dir.'/manifesto.json')){
    fwrite(STDERR,"Uso: php bin/radar-nacional-importar.php DIRETORIO [--dry-run]\n");exit(1);
}
$db=null;$exec=null;$n=0;$falhas=0;
try {
    $seed=json_decode(file_get_contents(__DIR__.'/../migrations/radar/lote-nacional-2026-12-07.json'),true,512,JSON_THROW_ON_ERROR);
    $permitidos=[];
    foreach($seed as $cert)foreach($cert['events'] as $a)foreach($a['docs']??[] as [$url,$nome,$tipo]){
        if($tipo==='pdf')$permitidos[$url][]=$cert['key'].':'.$a['id'];
    }
    $manifesto=json_decode(file_get_contents($dir.'/manifesto.json'),true,512,JSON_THROW_ON_ERROR);
    if(!is_array($manifesto)||count($manifesto)>10000)throw new RuntimeException('Manifesto inválido');
    if(!$dry){
        $cfg=Config::carregar(__DIR__.'/../config/config.php');
    if ($cfg->get('radar.habilitado', false) !== true) throw new RuntimeException('Radar desativado neste ambiente. Homologue antes de executar a coleta ou importação.');
        $db=App::conectar($cfg);$s3=AcervoRadar::abrir($cfg);
        $exec=$db->one("insert into radar.execucoes(fonte) values ('PORTAL_OFICIAL') returning id")['id'];
    }
    foreach($manifesto as $m){
        // HTML fica no artefato para curadoria; não é tratado como PDF oficial.
        if(($m['tipo']??'')!=='pdf')continue;
        $url=$m['url']??'';
        if(!isset($permitidos[$url])){$falhas++;continue;}
        try{
            if(($m['estado']??'')!=='baixado')throw new RuntimeException('Download indisponível: '.($m['erro']??''));
            $sha=(string)($m['sha256']??'');
            if(!preg_match('/^[a-f0-9]{64}$/D',$sha)||($m['arquivo']??'')!==$sha.'.pdf')throw new RuntimeException('Identificador inválido');
            $path=$dir.'/'.$sha.'.pdf';
            if(!is_file($path)||is_link($path)||filesize($path)>30*1024*1024)throw new RuntimeException('Arquivo inválido');
            $bytes=file_get_contents($path);
            if($bytes===false||strlen($bytes)!==(int)$m['bytes']||!hash_equals($sha,hash('sha256',$bytes))||!str_starts_with($bytes,'%PDF-')||!str_contains(substr($bytes,-4096),'%%EOF'))throw new RuntimeException('Integridade ou formato inválido');
            if($dry){echo "$sha ".strlen($bytes)." $url\n";$n++;continue;}
            $ids=[];
            foreach(array_unique($permitidos[$url]) as $ident){
                foreach($db->query("select d.id from radar.documentos d join radar.atos a on a.id=d.ato_id where a.fonte='PORTAL_OFICIAL' and a.identificador=? and d.url=?",[$ident,$url]) as $row)$ids[$row['id']]=true;
            }
            if(!$ids)throw new RuntimeException('Nenhum vínculo cadastrado');
            $obj="radar/sha256/$sha.pdf";
            if(!$s3->existe($obj))$s3->guardar($obj,$bytes);
            if(!hash_equals($sha,hash('sha256',$s3->ler($obj))))throw new RuntimeException('Hash S3 não confere');
            $db->transaction(function()use($db,$ids,$sha,$obj,$bytes){
                foreach(array_keys($ids) as $id){
                    $db->execute('insert into radar.versoes_documentais(documento_id,sha256,objeto,bytes) values (?,?,?,?) on conflict do nothing',[$id,$sha,$obj,strlen($bytes)]);
                    $db->execute("update radar.documentos set estado='armazenado',sha256=?,objeto=?,bytes=?,coletado_em=now(),erro=null where id=?",[$sha,$obj,strlen($bytes),$id]);
                }
            });
            $n++;
        }catch(Throwable $e){
            $falhas++;
            if($db)foreach(array_unique($permitidos[$url]) as $ident)$db->execute("update radar.documentos d set estado=case when d.estado='armazenado' then d.estado else 'falha' end,erro=? from radar.atos a where a.id=d.ato_id and a.fonte='PORTAL_OFICIAL' and a.identificador=? and d.url=?",[mb_substr($e->getMessage(),0,500),$ident,$url]);
            fwrite(STDERR,$url.': '.$e->getMessage().PHP_EOL);
        }
    }
    if($db)$db->execute("update radar.execucoes set fim=now(),estado=?,atos=?,erro=? where id=?",[$falhas?'parcial':'concluida',$n,$falhas?"$falhas falhas":null,$exec]);
    echo "PDFs conferidos: $n; falhas: $falhas\n";exit($falhas?2:0);
}catch(Throwable $e){
    if($db&&$exec)$db->execute("update radar.execucoes set fim=now(),estado='falha',atos=?,erro=? where id=?",[$n,mb_substr($e->getMessage(),0,500),$exec]);
    fwrite(STDERR,$e->getMessage().PHP_EOL);exit(1);
}
