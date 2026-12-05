<?php
declare(strict_types=1);

// Aplica um arquivo de migrations/ numa transação: php bin/migrar.php migrations/001_schema.sql
// Usa a mesma conexão da API (config/config.php ou DIZTUDO_DB_URL); rode com o papel dono do banco.
require __DIR__ . '/../src/bootstrap.php';

use DizTudo\App;
use DizTudo\Application\Config;

$arq = $argv[1] ?? '';
if (!is_file($arq)) { fwrite(STDERR, "uso: php bin/migrar.php migrations/NNN_nome.sql\n"); exit(1); }
$db = App::conectar(Config::carregar(__DIR__ . '/../config/config.php'));
$sql = implode("\n", array_filter(explode("\n", file_get_contents($arq)), fn($l) => !str_starts_with(ltrim($l), '--')));
$cmds = [];
$atual = '';
$aspas = false;
foreach (str_split($sql) as $ch) {
    if ($ch === "'") $aspas = !$aspas;
    if ($ch === ';' && !$aspas) { $cmds[] = trim($atual); $atual = ''; continue; }
    $atual .= $ch;
}
$cmds[] = trim($atual);
$cmds = array_values(array_filter($cmds, fn($c) => $c !== '' && !preg_match('/^(begin|commit)$/i', $c)));
$db->transaction(function () use ($db, $cmds) { foreach ($cmds as $c) $db->execute($c); });
echo count($cmds) . " comandos aplicados de $arq\n";
