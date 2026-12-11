<?php
declare(strict_types=1);

// Aceite da F1 do PD0031 (11/12/2026, autorizado pelo Diego): testa, a partir do cPanel, a conexão com o PostgreSQL 17
// da micro-2 na Oracle, só leitura e com sslmode=require, nas 7 bases vazias. Também confere que uma conexão sem SSL é
// recusada. Lê host, usuário e senha de um arquivo privado deixado pelo workflow oracle-teste-cpanel-micro2 (pasta 700),
// nunca mostra a senha e não mexe no config.php nem no banco atual. Grava o resultado em JSON (permissão 600).
//   php bin/diag-oracle-micro2.php /home/kovagsco/.oracle-micro2/teste.ini /home/kovagsco/diag-oracle-micro2.json

$credArq = $argv[1] ?? '';
$saida = $argv[2] ?? '';
if (PHP_SAPI !== 'cli' || $credArq === '' || $saida === '' || !is_file($credArq)) { echo "uso: diag-oracle-micro2.php credenciais.ini saida.json\n"; exit(1); }
$c = parse_ini_file($credArq, false, INI_SCANNER_RAW);
$host = (string)($c['host'] ?? '');
$usuario = (string)($c['usuario'] ?? '');
$senha = (string)($c['senha'] ?? '');
if (!filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || !preg_match('/^[a-z_]+$/', $usuario) || $senha === '') { echo "credenciais incompletas\n"; exit(1); }
$limpar = static fn(string $m): string => mb_substr(str_replace($senha, '***', $m), 0, 200);

$conectar = static function (string $base, string $ssl) use ($host, $usuario, $senha): PDO {
    return new PDO("pgsql:host=$host;port=5432;dbname=$base;sslmode=$ssl;connect_timeout=10", $usuario, $senha,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
};

$res = ['agora' => date('c'), 'php' => PHP_VERSION, 'pdo_pgsql' => extension_loaded('pdo_pgsql'), 'bases' => []];
foreach (['central', 'q_fcc', 'q_grupo_a', 'q_grupo_b', 'q_cebraspe', 'q_cebraspe_antigas', 'q_fgv'] as $base) {
    $t0 = microtime(true);
    try {
        $pdo = $conectar($base, 'require');
        $pdo->exec('set default_transaction_read_only = on');
        $r = $pdo->query("select current_setting('server_version') as versao, current_user as usuario, current_database() as base,
            s.ssl, s.version as tls, host(inet_client_addr()) as cliente, current_setting('transaction_read_only') as somente_leitura,
            (select count(*) from pg_class c join pg_namespace n on n.oid = c.relnamespace
              where c.relkind = 'r' and n.nspname not in ('pg_catalog', 'information_schema')) as tabelas
            from pg_stat_ssl s where s.pid = pg_backend_pid()")->fetch();
        $res['bases'][] = ['base' => $base, 'ok' => true, 'ms' => (int)round((microtime(true) - $t0) * 1000)] + $r;
        $pdo = null;
    } catch (\Throwable $e) {
        $res['bases'][] = ['base' => $base, 'ok' => false, 'erro' => $limpar($e->getMessage())];
    }
}
try {
    $conectar('central', 'disable');
    $res['sem_ssl_recusada'] = false;
} catch (\Throwable $e) {
    $res['sem_ssl_recusada'] = true;
    $res['sem_ssl_erro'] = $limpar($e->getMessage());
}
$res['todas_ok'] = count(array_filter($res['bases'], fn($b) => ($b['ok'] ?? false) && in_array($b['ssl'] ?? null, [true, 't', '1', 1], true))) === 7
    && $res['sem_ssl_recusada'];

umask(077);
file_put_contents($saida, json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
chmod($saida, 0600);
echo ($res['todas_ok'] ? 'ok' : 'com falhas') . "\n";
exit($res['todas_ok'] ? 0 : 2);
