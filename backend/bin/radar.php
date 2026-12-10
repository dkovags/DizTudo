<?php
declare(strict_types=1);
require __DIR__.'/../src/bootstrap.php';
use DizTudo\App;
use DizTudo\Application\Config;
use DizTudo\Application\ColetaRadar;
use DizTudo\Infra\Radar\Pncp;
use DizTudo\Infra\Radar\AcervoRadar;

$tipo=$argv[1]??'';
$de=$argv[2]??date('Y-m-d',strtotime('-1 day'));
$ate=$argv[3]??date('Y-m-d');
foreach ([$de,$ate] as $d) {
    $dt=DateTimeImmutable::createFromFormat('!Y-m-d',$d);
    if (!$dt || $dt->format('Y-m-d')!==$d) exit("Data inválida\n");
}
if (!in_array($tipo,['contrato','compra'],true)||$de>$ate|| (new DateTimeImmutable($de))->diff(new DateTimeImmutable($ate))->days>30) {
    fwrite(STDERR,"Uso: php bin/radar.php contrato|compra [AAAA-MM-DD] [AAAA-MM-DD] [modalidade para compra]; intervalo até 31 dias\n");exit(1);
}
$lock=fopen(sys_get_temp_dir().'/diztudo-radar-'.hash('sha256',__DIR__).'.lock','c');
if (!$lock||!flock($lock,LOCK_EX|LOCK_NB)) exit("Outra coleta em execução\n");
try {
    $cfg=Config::carregar(__DIR__.'/../config/config.php');
    if ($cfg->get('radar.habilitado', false) !== true) throw new RuntimeException('Radar desativado neste ambiente. Homologue antes de executar a coleta ou importação.');
    $c=new ColetaRadar(App::conectar($cfg),new Pncp(),AcervoRadar::abrir($cfg));
    $mods=$tipo==='compra'?(isset($argv[4])?[(int)$argv[4]]:[1,2,3,4,5,6,7,8,9,10,11,12,13]):[null];
    foreach($mods as $m) echo "Atos reconhecidos: ".$c->coletar($tipo,$de,$ate,$m).PHP_EOL;
} catch(Throwable $e) {fwrite(STDERR,$e->getMessage().PHP_EOL);exit(1);}
