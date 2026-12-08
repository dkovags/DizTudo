<?php
declare(strict_types=1);

// Inclui no config.php do servidor o bloco ia.classificacao (Claude Haiku pela API), sem a chave: o Diego cola a chave
// depois, entre as aspas de 'chave'. Roda uma vez pelo deploy (.cpanel.yml). Nunca mostra o conteúdo do config.php.
// Segurança: guarda uma cópia (config.php.antes-classificacao, permissão 600), confere a sintaxe do arquivo novo e que
// todo o resto do config continua igual; se algo não bater, o config.php fica como estava.
//   php bin/config-classificacao.php /caminho/config/config.php

$arq = $argv[1] ?? '';
if (PHP_SAPI !== 'cli' || $arq === '' || !is_file($arq)) { echo "config.php não encontrado\n"; exit(1); }
$ler = static fn(string $f): mixed => (static function () use ($f) { return require $f; })();
$antes = $ler($arq);
if (!is_array($antes) || !is_array($antes['ia'] ?? null)) { echo "config.php sem o bloco 'ia': nada alterado\n"; exit(1); }
if (array_key_exists('classificacao', $antes['ia'])) { echo "o bloco ia.classificacao já existe: nada alterado\n"; exit(0); }

$texto = (string)file_get_contents($arq);
if (preg_match_all("/^([ \t]*)'ia'[ \t]*=>[ \t]*\\[[ \t]*\r?\n/m", $texto, $m, PREG_OFFSET_CAPTURE) !== 1) {
    echo "não achei uma única linha 'ia' => [ no config.php: nada alterado\n";
    exit(1);
}
$recuo = $m[1][0][0] . '    ';
$fim = $m[0][0][1] + strlen($m[0][0][0]);
$linha = $recuo . "// classificação das questões pelo Claude Haiku (API da Anthropic): cole a chave entre as aspas de 'chave'\n"
    . $recuo . "'classificacao' => ['provedor' => 'anthropic', 'modelo' => 'claude-haiku-5-5', 'chave' => '', 'max_tokens' => 8000],\n";
$novo = substr($texto, 0, $fim) . $linha . substr($texto, $fim);

umask(077);
$tmp = dirname($arq) . '/.config-novo-' . getmypid() . '.php';
if (file_put_contents($tmp, $novo) === false) { echo "não consegui gravar o arquivo temporário: nada alterado\n"; exit(1); }
chmod($tmp, 0600);
$falhar = static function (string $motivo) use ($tmp): never { @unlink($tmp); echo "$motivo: nada alterado\n"; exit(1); };

$saida = [];
$codigo = 1;
exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($tmp) . ' 2>&1', $saida, $codigo);
if ($codigo !== 0) $falhar('o arquivo novo não passou na conferência de sintaxe');
$depois = $ler($tmp);
if (!is_array($depois) || ($depois['ia']['classificacao']['provedor'] ?? null) !== 'anthropic') $falhar('o bloco novo não foi lido como esperado');
unset($depois['ia']['classificacao']);
if ($depois !== $antes) $falhar('o resto do config.php mudaria');

$copia = $arq . '.antes-classificacao';
if (!is_file($copia)) {
    if (!copy($arq, $copia)) $falhar('não consegui guardar a cópia do config.php');
    chmod($copia, 0600);
}
if (!rename($tmp, $arq)) $falhar('não consegui substituir o config.php');
chmod($arq, 0600);
echo "bloco ia.classificacao incluído no config.php (falta só a chave); cópia anterior em config.php.antes-classificacao\n";
exit(0);
