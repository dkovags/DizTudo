<?php
declare(strict_types=1);

// Aplica um arquivo de migrations/ numa transação: php bin/migrar.php migrations/001_schema.sql
// Usa a mesma conexão da API (config/config.php ou DIZTUDO_DB_URL); rode com o papel dono do banco.
require __DIR__ . '/../src/bootstrap.php';

use DizTudo\App;
use DizTudo\Application\Config;

// Com --bases, aplica em todas as bases de questões configuradas (migrations/bancas/): php bin/migrar.php --bases migrations/bancas/001_questoes.sql
$nasBases = ($argv[1] ?? '') === '--bases';
$arq = $argv[$nasBases ? 2 : 1] ?? '';
if (!is_file($arq)) { fwrite(STDERR, "uso: php bin/migrar.php [--bases] migrations/NNN_nome.sql\n"); exit(1); }
$config = Config::carregar(__DIR__ . '/../config/config.php');
$db = App::conectar($config);
$alvos = $nasBases ? \DizTudo\Infra\Db\BasesQuestoes::doConfig($config, $db)->todas() : ['central' => $db];
$cmds = \DizTudo\Infra\Db\Migracao::comandos((string)file_get_contents($arq));   // respeita aspas e blocos $$ (funções)
foreach ($alvos as $nome => $alvo) {
    $alvo->transaction(function () use ($alvo, $cmds) { foreach ($cmds as $c) $alvo->execute($c); });
    echo count($cmds) . " comandos aplicados de $arq em $nome\n";
}
