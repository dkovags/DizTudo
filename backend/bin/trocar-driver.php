<?php
declare(strict_types=1);

// PD0031, F2 (aprovada pelo Diego no chat): troca db.driver de 'neon_http' para 'pdo' no config.php do servidor, ainda no
// Neon. Só muda essa linha; as URLs continuam as mesmas. Roda uma vez pelo deploy (.cpanel.yml). Nunca mostra o config.php
// nem as conexões.
// Antes de mudar: confere que todas as conexões (central e bases de questões) são do Neon, pooled, com sslmode=require, e
// que cada uma responde pelo PDO. Depois de mudar: testes de fumaça com o config novo (leitura na central e em cada base,
// escrita numa transação na central). Se o teste de fumaça falhar, volta sozinho para a cópia config.php.antes-pdo.
// Resultado em diztudo.backup_execucoes (tarefa troca_driver) e na saída (log privado).
//   php bin/trocar-driver.php /caminho/config/config.php
// Volta manual: restaurar config.php.antes-pdo.

$arq = $argv[1] ?? '';
if (PHP_SAPI !== 'cli' || $arq === '' || !is_file($arq)) { echo "uso: trocar-driver.php config.php\n"; exit(1); }
require __DIR__ . '/../src/bootstrap.php';

$teste = getenv('DIZTUDO_TESTE_TROCA_DRIVER') === '1';   // só nos testes: aceita PostgreSQL local fora do Neon
$ler = static fn(string $f): mixed => (static function () use ($f) { return require $f; })();
$limpar = static fn(string $m): string => mb_substr(
    preg_replace(['~postgres(ql)?://\S+~i', '~(password|senha|npg_)\S*~i'], ['[conexão]', '***'], $m), 0, 200);
$ms = static fn(float $t0): int => (int)round((microtime(true) - $t0) * 1000);
$res = ['agora' => date('c'), 'pdo_pgsql' => extension_loaded('pdo_pgsql')];

// a API de verdade (PHP web), com um cookie de sessão inventado: precisa consultar o banco e responder 401 sem_sessao.
// Um erro de banco (por exemplo, o PHP web sem pdo_pgsql) vira 500.
$urlApi = getenv('DIZTUDO_TESTE_URL_API') ?: ($teste ? '' : 'https://kovags.com/api/diztudo');
$web = static function (array $cfg) use ($urlApi, $ms): array {
    if ($urlApi === '') return ['ok' => true, 'pulado' => true];
    $t0 = microtime(true);
    $h = curl_init($urlApi . '/eu');
    curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_COOKIE => (string)($cfg['sessao']['cookie'] ?? 'diztudo_sessao') . '=' . bin2hex(random_bytes(24))]);
    $corpo = (string)curl_exec($h);
    $http = (int)curl_getinfo($h, CURLINFO_RESPONSE_CODE);
    $codigo = (string)(json_decode($corpo, true)['codigo'] ?? '');
    return ['ok' => $http === 401 && $codigo === 'sem_sessao', 'http' => $http, 'codigo' => preg_replace('/[^a-z_]/', '', $codigo), 'ms' => $ms($t0)];
};

// grava o resultado na central com o driver que estiver funcionando; nunca derruba o script
$registrar = static function (string $situacao, array $res, array $cfg) use ($limpar): void {
    $url = (string)($cfg['db']['url'] ?? '');
    $json = json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    foreach ([\DizTudo\Infra\Db\PdoDatabase::class, \DizTudo\Infra\Db\NeonHttpDatabase::class] as $classe) {
        try {
            (new $classe($url))->execute("insert into diztudo.backup_execucoes (tarefa, situacao, detalhe) values ('troca_driver', ?, ?::jsonb)",
                [$situacao, $json]);
            return;
        } catch (\Throwable $e) {
            echo 'registro com ' . basename(str_replace('\\', '/', $classe)) . ' falhou: ' . $limpar($e->getMessage()) . "\n";
        }
    }
};
$fim = static function (int $codigo, string $situacao, string $msg, array $res, array $cfg) use ($registrar): never {
    $res['resultado'] = $msg;
    $registrar($situacao, $res, $cfg);
    echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n$msg\n";
    exit($codigo);
};

$antes = $ler($arq);
if (!is_array($antes) || !is_array($antes['db'] ?? null) || empty($antes['db']['url'])) { echo "config.php sem db.url: nada alterado\n"; exit(1); }
$driver = (string)($antes['db']['driver'] ?? '');
if ($driver === 'pdo') { echo "db.driver já é pdo: nada a fazer\n"; exit(0); }
if ($driver !== 'neon_http') { echo "db.driver inesperado: nada alterado\n"; exit(1); }
if (!extension_loaded('pdo_pgsql')) $fim(1, 'falhou', 'pdo_pgsql indisponível no PHP CLI: nada alterado', $res, $antes);

// 1. todas as conexões: Neon, pooled, sslmode=require
$conexoes = ['central' => (string)$antes['db']['url']];
foreach ((array)($antes['questoes_bases'] ?? []) as $id => $u) if (is_string($u) && $u !== '') $conexoes[(string)$id] = $u;
$ok = true;
foreach ($conexoes as $id => $u) {
    $p = parse_url($u) ?: [];
    parse_str($p['query'] ?? '', $q);
    $host = (string)($p['host'] ?? '');
    $c = ['neon' => str_ends_with($host, '.neon.tech'), 'pooled' => (bool)preg_match('/^ep-[a-z0-9-]+-pooler\./', $host),
          'sslmode' => preg_replace('/[^a-z-]/', '', (string)($q['sslmode'] ?? 'ausente'))];
    if ($teste) { $c['neon'] = $c['pooled'] = true; if ($c['sslmode'] === 'disable') $c['sslmode'] = 'require'; }
    $ok = $ok && $c['neon'] && $c['pooled'] && $c['sslmode'] === 'require';
    $res['conexoes'][$id] = $c;
}
if (!$ok) $fim(1, 'falhou', 'alguma conexão não é Neon pooled com sslmode=require: nada alterado', $res, $antes);

// 2. cada conexão responde pelo PDO (só leitura)
foreach ($conexoes as $id => $u) {
    $t0 = microtime(true);
    try {
        $r = (new \DizTudo\Infra\Db\PdoDatabase($u))->one('select current_database() as d, current_user as u, split_part(version(), \' \', 2) as v');
        $res['antes'][$id] = ['ok' => true, 'ms' => $ms($t0), 'papel' => (string)($r['u'] ?? ''), 'versao' => (string)($r['v'] ?? '')];
    } catch (\Throwable $e) {
        $res['antes'][$id] = ['ok' => false, 'ms' => $ms($t0), 'erro' => $limpar($e->getMessage())];
        $ok = false;
    }
}
if (!$ok) $fim(1, 'falhou', 'alguma conexão não respondeu pelo PDO: nada alterado', $res, $antes);
$res['antes']['api_web'] = $web($antes);
if (!$res['antes']['api_web']['ok']) $fim(1, 'falhou', 'a API não respondeu como esperado antes da troca: nada alterado', $res, $antes);

// 3. config novo: só a linha do driver muda
$texto = (string)file_get_contents($arq);
if (preg_match_all("/^([ \t]*)'db'[ \t]*=>[ \t]*\\[(.*?)^\\1\\],?[ \t]*\r?\n/ms", $texto, $m, PREG_OFFSET_CAPTURE) !== 1) {
    $fim(1, 'falhou', "não achei um único bloco 'db' => [ ... ] no config.php: nada alterado", $res, $antes);
}
$bloco = $m[0][0][0];
$novoBloco = preg_replace("/('driver'[ \t]*=>[ \t]*)'neon_http'[ \t]*,[^\r\n]*/",
    "\$1'pdo',   // PD0031 F2 em " . date('d/m/Y') . ": antes neon_http (cópia em config.php.antes-pdo)", $bloco, -1, $trocas);
if ($trocas !== 1) $fim(1, 'falhou', "não achei uma única linha 'driver' => 'neon_http', no bloco 'db': nada alterado", $res, $antes);
$novo = substr($texto, 0, $m[0][0][1]) . $novoBloco . substr($texto, $m[0][0][1] + strlen($bloco));

umask(077);
$tmp = dirname($arq) . '/.config-novo-' . getmypid() . '.php';
if (file_put_contents($tmp, $novo) === false) $fim(1, 'falhou', 'não consegui gravar o arquivo temporário: nada alterado', $res, $antes);
chmod($tmp, 0600);
$falhar = static function (string $motivo) use ($tmp, $fim, $res, $antes): never { @unlink($tmp); $fim(1, 'falhou', "$motivo: nada alterado", $res, $antes); };
$saida = []; $codigo = 1;
exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($tmp) . ' 2>&1', $saida, $codigo);
if ($codigo !== 0) $falhar('o arquivo novo não passou na conferência de sintaxe');
$depois = $ler($tmp);
if (!is_array($depois) || ($depois['db']['driver'] ?? '') !== 'pdo') $falhar('o arquivo novo não foi lido como esperado');
$comparar = $depois;
$comparar['db']['driver'] = $driver;
if ($comparar !== $antes) $falhar('o resto do config.php mudaria');
$copia = $arq . '.antes-pdo';
if (!is_file($copia)) {
    if (!copy($arq, $copia)) $falhar('não consegui guardar a cópia do config.php');
    chmod($copia, 0600);
}
if (($ler($copia)['db']['driver'] ?? '') !== 'neon_http') $falhar('a cópia config.php.antes-pdo não tem o driver neon_http');
if (!rename($tmp, $arq)) $falhar('não consegui substituir o config.php');
chmod($arq, 0600);
$res['config_trocado'] = true;

// 4. testes de fumaça com o config novo, pelo mesmo caminho da API
$voltar = static function (string $motivo) use ($arq, $copia, $ler, $fim, &$res, $antes): never {
    $tmp = dirname($arq) . '/.config-volta-' . getmypid() . '.php';
    $voltou = copy($copia, $tmp) && chmod($tmp, 0600) && rename($tmp, $arq)
        && (($ler($arq)['db']['driver'] ?? '') === 'neon_http');
    $res['revertido'] = $voltou;
    $fim(1, 'falhou', $voltou ? "$motivo: config.php voltou para neon_http" : "$motivo: ATENÇÃO, não consegui voltar o config.php sozinho", $res, $antes);
};
try {
    $config = \DizTudo\Application\Config::carregar($arq);
    $db = \DizTudo\App::conectar($config);
    if (!$db instanceof \DizTudo\Infra\Db\PdoDatabase) $voltar('a API não passou a usar o PDO');
    $t0 = microtime(true);
    $n = (int)($db->one('select count(*) as n from diztudo.questoes_bases')['n'] ?? -1);
    $res['fumaca']['central_leitura'] = ['ok' => $n >= 0, 'ms' => $ms($t0), 'bases_no_registro' => $n];
    $t0 = microtime(true);
    $visto = $db->transaction(function () use ($db) {
        $id = (string)($db->one("insert into diztudo.backup_execucoes (tarefa, situacao, detalhe) values ('troca_driver_teste', 'ok', '{\"fase\":\"escrita\"}'::jsonb) returning id")['id'] ?? '');
        return $id !== '' && $db->one('select 1 as x from diztudo.backup_execucoes where id = ?', [$id]) !== null;
    });
    $res['fumaca']['central_escrita'] = ['ok' => $visto, 'ms' => $ms($t0)];
    if (!$visto) $voltar('a escrita de teste na central não foi lida de volta');
    $bases = \DizTudo\Infra\Db\BasesQuestoes::doConfig($config, $db);
    $todas = $bases->todas();
    foreach ($todas as $id => $b) {
        $t0 = microtime(true);
        try {
            if (!$b instanceof \DizTudo\Infra\Db\PdoDatabase) throw new \RuntimeException('base sem PDO');
            $e = $b->one('select exists(select 1 from diztudo.cadernos) as e');
            $res['fumaca']['bases'][$id] = ['ok' => $e !== null, 'ms' => $ms($t0)];
            if ($e === null) $voltar("a base $id não respondeu");
        } catch (\Throwable $ex) {
            $res['fumaca']['bases'][$id] = ['ok' => false, 'ms' => $ms($t0), 'erro' => $limpar($ex->getMessage())];
            $voltar("a base $id falhou no teste");
        }
    }
    $res['fumaca']['bases_testadas'] = count($todas);
    $res['fumaca']['bases_no_config'] = count($conexoes) - 1;
    $res['fumaca']['bancas_configuradas'] = count($bases->bancasConfiguradas());
    sleep(3);   // o PHP web relê o config.php (opcache confere a data do arquivo)
    $res['fumaca']['api_web'] = $web($depois);
    if (!$res['fumaca']['api_web']['ok']) $voltar('a API (PHP web) não respondeu como esperado com o pdo');
} catch (\Throwable $e) {
    $res['fumaca']['erro'] = $limpar($e->getMessage());
    $voltar('teste de fumaça interrompido');
}
$fim(0, 'ok', 'config.php passou a usar o driver pdo; cópia anterior em config.php.antes-pdo', $res, $depois);
