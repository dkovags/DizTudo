<?php
declare(strict_types=1);

// Acervo de provas da Cebraspe (para o cron do cPanel):
//   php bin/acervo.php sondar            – confere o ambiente (pdftotext, acesso à banca e ao banco)
//   php bin/acervo.php catalogo          – copia o catálogo oficial de concursos e arquivos
//   php bin/acervo.php extrair [N]       – extrai o texto de até N arquivos pendentes (padrão 40)
//   php bin/acervo.php trabalhar         – catálogo uma vez por dia e extração do que couber
//   php bin/acervo.php resumo
require __DIR__ . '/../src/bootstrap.php';

use DizTudo\App;
use DizTudo\Application\AcervoService;
use DizTudo\Application\Config;
use DizTudo\Infra\Cebraspe\ClienteCebraspe;
use DizTudo\Infra\Pdf\ExtratorPdf;
use DizTudo\Repository\AcervoRepository;

$cmd = $argv[1] ?? 'resumo';
$log = fn(string $m) => print(date('Y-m-d H:i:s') . " $m\n");
$trava = fopen(sys_get_temp_dir() . '/diztudo_acervo.lock', 'c');
if (!flock($trava, LOCK_EX | LOCK_NB)) { $log('outra execução em andamento'); exit(0); }

$db = App::conectar(Config::carregar(__DIR__ . '/../config/config.php'));
$repo = new AcervoRepository($db);
$pdf = ExtratorPdf::doServidor();
$servico = new AcervoService(new ClienteCebraspe(), $repo, $pdf);
$marca = __DIR__ . '/../acervo_catalogo.txt';

switch ($cmd) {
    case 'sondar':
        $log('pdftotext: ' . ($pdf->disponivel() ? 'sim' : 'não') . '; proc_open: ' . (function_exists('proc_open') ? 'sim' : 'não'));
        $log('concursos encerrados na banca: ' . count((new ClienteCebraspe())->listar('encerrado')));
        $log('banco: ' . json_encode($repo->resumo(), JSON_UNESCAPED_UNICODE));
        break;
    case 'catalogo':
        $r = $servico->sincronizarCatalogo($log);
        file_put_contents($marca, date('c'));
        $log('catálogo: ' . json_encode($r, JSON_UNESCAPED_UNICODE));
        break;
    case 'extrair':
        $log('extração: ' . json_encode($servico->extrair((int)($argv[2] ?? 40), $log), JSON_UNESCAPED_UNICODE));
        break;
    case 'trabalhar':
        if (!is_file($marca) || filemtime($marca) < time() - 86400) {
            $r = $servico->sincronizarCatalogo($log, 600);
            if (!in_array('tempo esgotado', $r['falhas'], true)) file_put_contents($marca, date('c'));
            $log('catálogo: ' . json_encode(['eventos' => $r['eventos'], 'arquivos' => $r['arquivos'], 'falhas' => count($r['falhas'])]));
        }
        $log('extração: ' . json_encode($servico->extrair(60, $log, 600)));
        break;
    default:
        $log('resumo: ' . json_encode($repo->resumo(), JSON_UNESCAPED_UNICODE));
}
