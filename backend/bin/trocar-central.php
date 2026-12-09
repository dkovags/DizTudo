<?php
declare(strict_types=1);

// Troca o banco central do config.php do servidor pelo projeto Neon novo (09/12/2026: o antigo foi suspenso por cota).
// A string de conexão vem da API do Neon com a chave neon.api_key do próprio config.php: ninguém a digita e ela não passa
// pelo Git nem pela conversa. Também desliga a leitura do estado da versão antiga (migracao.legado = false), que dependia
// de uma função do banco antigo. Roda uma vez pelo deploy (.cpanel.yml). Nunca mostra o conteúdo do config.php.
// Segurança: confere que a base nova responde e está preparada para a restauração, guarda uma cópia
// (config.php.antes-central, permissão 600), confere a sintaxe e que o resto do config continua igual.
//   php bin/trocar-central.php /caminho/config/config.php <projeto> <branch>

$arq = $argv[1] ?? '';
$projeto = $argv[2] ?? '';
$branch = $argv[3] ?? '';
if (PHP_SAPI !== 'cli' || $arq === '' || !is_file($arq) || !preg_match('/^[a-z0-9-]+$/', $projeto) || !preg_match('/^br-[a-z0-9-]+$/', $branch)) {
    echo "uso: trocar-central.php config.php projeto branch\n"; exit(1);
}
require __DIR__ . '/../src/bootstrap.php';
$ler = static fn(string $f): mixed => (static function () use ($f) { return require $f; })();
$antes = $ler($arq);
if (!is_array($antes) || !is_array($antes['db'] ?? null) || empty($antes['db']['url'])) { echo "config.php sem db.url: nada alterado\n"; exit(1); }
$chave = (string)($antes['neon']['api_key'] ?? '');
if ($chave === '') { echo "config.php sem neon.api_key: nada alterado\n"; exit(1); }
if (str_contains((string)$antes['db']['url'], "@") && ($antes['db']['projeto'] ?? '') === $projeto) { echo "db.url já aponta para $projeto\n"; exit(0); }

$teste = getenv('DIZTUDO_TESTE_URI') ?: '';   // só nos testes: conexão dada, sem API nem base
if ($teste === '') {
$h = curl_init("https://console.neon.tech/api/v2/projects/$projeto/connection_uri?" . http_build_query(
    ['branch_id' => $branch, 'database_name' => 'neondb', 'role_name' => 'diztudo_api', 'pooled' => 'true']));
curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $chave, 'Accept: application/json']]);
$corpo = (string)curl_exec($h);
$cod = (int)curl_getinfo($h, CURLINFO_RESPONSE_CODE);
$uri = (string)(json_decode($corpo, true)['uri'] ?? '');
if ($cod !== 200 || !str_starts_with($uri, 'postgresql://diztudo_api:')) { echo "a API do Neon não devolveu a conexão (HTTP $cod): nada alterado\n"; exit(1); }

// a base nova responde e está preparada?
try {
    $db = new \DizTudo\Infra\Db\NeonHttpDatabase($uri);
    $ctl = $db->one("select fase from public.restauracao where tabela = '_controle'");
    if (!$ctl) { echo "a base nova não tem a linha de controle da restauração: nada alterado\n"; exit(1); }
} catch (\Throwable $e) {
    echo 'a base nova não respondeu: ' . mb_substr(str_replace($uri, '[conexão]', $e->getMessage()), 0, 200) . ": nada alterado\n"; exit(1);
}
} else { $uri = $teste; $db = null; }

$texto = (string)file_get_contents($arq);
if (preg_match_all("/^([ \t]*)'db'[ \t]*=>[ \t]*\\[(.*?)^\\1\\],?[ \t]*\r?\n/ms", $texto, $m, PREG_OFFSET_CAPTURE) !== 1) {
    echo "não achei um único bloco 'db' => [ ... ] no config.php: nada alterado\n"; exit(1);
}
$bloco = $m[0][0][0];
$novoBloco = preg_replace_callback("/('url'[ \t]*=>[ \t]*)'[^']*'/", fn($x) => $x[1] . var_export($uri, true), $bloco, 1, $trocas);
if ($trocas !== 1) { echo "não achei a linha 'url' no bloco 'db': nada alterado\n"; exit(1); }
$recuo = $m[1][0][0] . '    ';
$novoBloco = preg_replace("/^([ \t]*)'url'/m", "$1'projeto' => " . var_export($projeto, true) . ",   // projeto Neon da central (trocado em " . date('d/m/Y') . ")\n$1'url'", $novoBloco, 1);
$novo = substr($texto, 0, $m[0][0][1]) . $novoBloco . substr($texto, $m[0][0][1] + strlen($bloco));
if (!array_key_exists('migracao', $antes)) {
    $novo = preg_replace("/\\];\\s*$/", "\n    // estado da versão anterior: a função que o lia ficou no banco antigo\n    'migracao' => ['legado' => false],\n];\n", $novo, 1);
}

umask(077);
$tmp = dirname($arq) . '/.config-novo-' . getmypid() . '.php';
if (file_put_contents($tmp, $novo) === false) { echo "não consegui gravar o arquivo temporário: nada alterado\n"; exit(1); }
chmod($tmp, 0600);
$falhar = static function (string $motivo) use ($tmp): never { @unlink($tmp); echo "$motivo: nada alterado\n"; exit(1); };
$saida = []; $codigo = 1;
exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($tmp) . ' 2>&1', $saida, $codigo);
if ($codigo !== 0) $falhar('o arquivo novo não passou na conferência de sintaxe');
$depois = $ler($tmp);
if (!is_array($depois) || ($depois['db']['url'] ?? '') !== $uri || ($depois['migracao']['legado'] ?? null) !== false) $falhar('o arquivo novo não foi lido como esperado');
$comparar = $depois;
$comparar['db']['url'] = $antes['db']['url'];
unset($comparar['db']['projeto']);
if (!array_key_exists('migracao', $antes)) unset($comparar['migracao']);
if ($comparar !== $antes) $falhar('o resto do config.php mudaria');
$copia = $arq . '.antes-central';
if (!is_file($copia)) {
    if (!copy($arq, $copia)) $falhar('não consegui guardar a cópia do config.php');
    chmod($copia, 0600);
}
if (!rename($tmp, $arq)) $falhar('não consegui substituir o config.php');
chmod($arq, 0600);
if ($db) try { $db->execute("insert into public.restauracao (tabela, fase, erro) values ('_troca', 'config', null) on conflict (tabela) do update set fase = 'config', atualizado_em = now()"); } catch (\Throwable) {}
echo "config.php aponta para a central nova ($projeto); cópia anterior em config.php.antes-central\n";
exit(0);
