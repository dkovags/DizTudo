<?php
declare(strict_types=1);

// Acervo de provas da Cebraspe (para o cron do cPanel):
//   php bin/acervo.php sondar            – confere o ambiente (pdftotext, acesso à banca e ao banco)
//   php bin/acervo.php catalogo          – copia o catálogo oficial de concursos e arquivos
//   php bin/acervo.php extrair [N]       – guarda o PDF e extrai o texto de até N arquivos pendentes (padrão 40)
//   php bin/acervo.php trabalhar         – catálogo uma vez por dia e extração do que couber
//   php bin/acervo.php resumo
require __DIR__ . '/../src/bootstrap.php';

use DizTudo\App;
use DizTudo\Application\AcervoService;
use DizTudo\Application\Config;
use DizTudo\Infra\Armazenamento\ClienteS3;
use DizTudo\Infra\Cebraspe\ClienteCebraspe;
use DizTudo\Infra\Pdf\ExtratorPdf;
use DizTudo\Repository\AcervoRepository;

$cmd = $argv[1] ?? 'resumo';
$log = fn(string $m) => print(date('Y-m-d H:i:s') . " $m\n");
$trava = fopen(sys_get_temp_dir() . '/diztudo_acervo.lock', 'c');
if (!flock($trava, LOCK_EX | LOCK_NB)) { $log('outra execução em andamento'); exit(0); }

$config = Config::carregar(__DIR__ . '/../config/config.php');
$db = App::conectar($config);
$s3 = $config->get('armazenamento.endpoint')
    ? new ClienteS3((string)$config->get('armazenamento.endpoint'), (string)$config->get('armazenamento.regiao'),
        (string)$config->exigir('armazenamento.chave'), (string)$config->exigir('armazenamento.segredo'), (string)$config->get('armazenamento.bucket', 'provas'))
    : null;
$repo = new AcervoRepository($db);
$pdf = ExtratorPdf::doServidor();
$servico = new AcervoService(new ClienteCebraspe(), $repo, $pdf, $s3);
$marca = __DIR__ . '/../acervo_catalogo.txt';

switch ($cmd) {
    case 'sondar':
        $log('extrator: ' . $pdf->descricao() . '; proc_open: ' . (function_exists('proc_open') ? 'sim' : 'não')
            . '; armazenamento: ' . ($s3 ? 'configurado' : 'não'));
        if ($s3) {
            try { $s3->guardar('sonda/ok.txt', 'ok ' . date('c'), 'text/plain'); $log('armazenamento: gravação ok, leitura ' . ($s3->existe('sonda/ok.txt') ? 'ok' : 'falhou')); }
            catch (\Throwable $e) { $log('armazenamento: ' . $e->getMessage()); }
        }
        $log('concursos encerrados na banca: ' . count((new ClienteCebraspe())->listar('encerrado')));
        $log('banco: ' . json_encode($repo->resumo(), JSON_UNESCAPED_UNICODE));
        break;
    case 'catalogo':
        $r = $servico->sincronizarCatalogo($log, 3000, false);
        file_put_contents($marca, 'catalogo-v2 ' . date('c'));
        $log('catálogo: ' . json_encode($r, JSON_UNESCAPED_UNICODE));
        break;
    case 'extrair':
        $log('processamento: ' . json_encode($servico->processar((int)($argv[2] ?? 40), $log), JSON_UNESCAPED_UNICODE));
        break;
    case 'trabalhar':
        // A versão do catálogo muda quando ele passa a trazer coisas novas (v2: editais); aí ele é refeito por inteiro.
        $versao = 'catalogo-v2';
        $atual = is_file($marca) ? (string)file_get_contents($marca) : '';
        if (!str_contains($atual, $versao) || filemtime($marca) < time() - 86400) {
            $r = $servico->sincronizarCatalogo($log, 600, str_contains($atual, $versao));
            if (!in_array('tempo esgotado', $r['falhas'], true)) file_put_contents($marca, $versao . ' ' . date('c'));
            $log('catálogo: ' . json_encode(['eventos' => $r['eventos'], 'arquivos' => $r['arquivos'], 'falhas' => count($r['falhas'])]));
        }
        $log('processamento: ' . json_encode($servico->processar(300, $log, 520)));
        break;
    default:
        $log('resumo: ' . json_encode($repo->resumo(), JSON_UNESCAPED_UNICODE));
}
