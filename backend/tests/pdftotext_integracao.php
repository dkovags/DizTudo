<?php
declare(strict_types=1);

// Instalador do pdftotext do Xpdf com o pacote oficial já baixado (sem rede) e extração de um PDF:
//   DIZTUDO_TESTE_XPDF=/caminho/xpdf-tools-linux-4.06.tar.gz [DIZTUDO_TESTE_PDF=/caminho/prova.pdf] php tests/pdftotext_integracao.php
require __DIR__ . '/../src/bootstrap.php';

use DizTudo\Infra\Pdf\ExtratorPdf;
use DizTudo\Infra\Pdf\InstaladorPdftotext;

$pacote = getenv('DIZTUDO_TESTE_XPDF') ?: exit("defina DIZTUDO_TESTE_XPDF (pacote xpdf-tools-linux-4.06.tar.gz)\n");
$falhas = 0;
$ok = function (bool $c, string $nome) use (&$falhas) { if (!$c) { $falhas++; echo "FALHOU: $nome\n"; } else echo "ok: $nome\n"; };
$dir = sys_get_temp_dir() . '/dz_xpdf_int_' . getmypid();
$inst = new InstaladorPdftotext("$dir/bin/pdftotext", fn(string $u) => (string)file_get_contents($pacote));
$r = $inst->garantir();
$ok($r['situacao'] === 'instalado' && $inst->instalado(), 'instala a partir do pacote conferido: ' . json_encode($r));
$ok($inst->garantir()['situacao'] === 'ja_instalado', 'segunda vez não baixa de novo');
$ok(substr(sprintf('%o', fileperms("$dir/bin/pdftotext")), -3) === '755', 'permissão 755');
if ($pdf = getenv('DIZTUDO_TESTE_PDF')) {
    $ex = new ExtratorPdf("$dir/bin/pdftotext");
    $t0 = microtime(true);
    $r = $ex->extrair((string)file_get_contents($pdf));
    $ok($r['paginas'] > 1 && preg_match('/^\(A\) /m', $r['texto']) === 1, sprintf('extrai %d páginas em %.2f s, alternativas no começo da linha', $r['paginas'], microtime(true) - $t0));
}
@unlink("$dir/bin/pdftotext"); @rmdir("$dir/bin"); @rmdir($dir);
echo $falhas ? "$falhas falharam\n" : "pdftotext: tudo certo\n";
exit($falhas ? 1 : 0);
