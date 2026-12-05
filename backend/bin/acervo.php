<?php
declare(strict_types=1);

// Acervo de provas da Cebraspe (para o cron do cPanel):
//   php bin/acervo.php sondar            – confere o ambiente (pdftotext, acesso à banca e ao banco)
//   php bin/acervo.php catalogo          – copia o catálogo oficial de concursos e arquivos
//   php bin/acervo.php extrair [N]       – guarda o PDF e extrai o texto de até N arquivos pendentes (padrão 40)
//   php bin/acervo.php trabalhar [banca] – catálogo uma vez por dia e extração do que couber; com a banca
//                                          (cebraspe, fgv ou fcc), só ela, com trava própria: uma tarefa agendada
//                                          por banca roda as três em paralelo
//   php bin/acervo.php resumo
require __DIR__ . '/../src/bootstrap.php';

use DizTudo\App;
use DizTudo\Application\AcervoService;
use DizTudo\Application\Config;
use DizTudo\Infra\Armazenamento\ClienteS3;
use DizTudo\Infra\Cebraspe\ClienteCebraspe;
use DizTudo\Infra\Fgv\ClienteFgv;
use DizTudo\Infra\EstudeGratis\ClienteEstudeGratis;
use DizTudo\Infra\Pdf\ExtratorPdf;
use DizTudo\Repository\AcervoRepository;

$cmd = $argv[1] ?? 'resumo';
$log = fn(string $m) => print(date('Y-m-d H:i:s') . " $m\n");
$soBanca = ($cmd === 'trabalhar' && isset($argv[2])) ? $argv[2] : null;
if ($soBanca !== null && !in_array($soBanca, ['cebraspe', 'fgv', 'fcc'], true)) { $log("banca desconhecida: $soBanca"); exit(1); }
$trava = fopen(sys_get_temp_dir() . '/diztudo_acervo' . ($soBanca ? "_$soBanca" : '') . '.lock', 'c');
if (!flock($trava, LOCK_EX | LOCK_NB)) { $log('outra execução em andamento'); exit(0); }

$config = Config::carregar(__DIR__ . '/../config/config.php');
$db = App::conectar($config);
// armazenamento por banca: 'armazenamento' (Cebraspe) e 'armazenamento_fgv' (FGV), cada um num projeto do Neon
$armazenamentos = [];
foreach (['cebraspe' => 'armazenamento', 'fgv' => 'armazenamento_fgv', 'fcc' => 'armazenamento_fcc'] as $banca => $chave) {
    if ($config->get("$chave.endpoint")) {
        $armazenamentos[$banca] = new ClienteS3((string)$config->get("$chave.endpoint"), (string)$config->get("$chave.regiao"),
            (string)$config->exigir("$chave.chave"), (string)$config->exigir("$chave.segredo"), (string)$config->get("$chave.bucket", 'provas'));
    }
}
$s3 = $armazenamentos['cebraspe'] ?? null;
$repo = new AcervoRepository($db);
$pdf = ExtratorPdf::doServidor();
$servico = new AcervoService(new ClienteCebraspe(), $repo, $pdf, $armazenamentos, new ClienteFgv(), new ClienteEstudeGratis());
$marca = __DIR__ . '/../acervo_catalogo.txt';

switch ($cmd) {
    case 'sondar':
        $log('extrator: ' . $pdf->descricao() . '; proc_open: ' . (function_exists('proc_open') ? 'sim' : 'não')
            . '; armazenamento: ' . (implode(', ', array_keys($armazenamentos)) ?: 'não'));
        foreach ($armazenamentos as $banca => $s) {
            try { $s->guardar('sonda/ok.txt', 'ok ' . date('c'), 'text/plain'); $log("armazenamento $banca: gravação ok, leitura " . ($s->existe('sonda/ok.txt') ? 'ok' : 'falhou')); }
            catch (\Throwable $e) { $log("armazenamento $banca: " . $e->getMessage()); }
        }
        $log('concursos encerrados na banca: ' . count((new ClienteCebraspe())->listar('encerrado')));
        $log('banco: ' . json_encode($repo->resumo(), JSON_UNESCAPED_UNICODE));
        break;
    case 'catalogo':
        $r = $servico->sincronizarCatalogo($log, 3000, false);
        $log('catálogo cebraspe: ' . json_encode(['eventos' => $r['eventos'], 'arquivos' => $r['arquivos'], 'falhas' => count($r['falhas'])]));
        $r = $servico->sincronizarFgv($log, 3000, false);
        $log('catálogo fgv: ' . json_encode(['eventos' => $r['eventos'], 'arquivos' => $r['arquivos'], 'falhas' => count($r['falhas'])]));
        $r = $servico->sincronizarAgregador('fcc', $log, 3000, false);
        $log('catálogo fcc: ' . json_encode(['eventos' => $r['eventos'], 'arquivos' => $r['arquivos'], 'falhas' => count($r['falhas'])]));
        file_put_contents($marca, 'catalogo-v4 ' . date('c'));
        break;
    case 'extrair':
        $log('processamento: ' . json_encode($servico->processar((int)($argv[2] ?? 40), $log), JSON_UNESCAPED_UNICODE));
        break;
    case 'trabalhar':
        if ($soBanca !== null) {
            // Uma banca só: catálogo dela uma vez por dia (retomando de onde parou) e a fila só dela.
            $marcaBanca = __DIR__ . "/../acervo_catalogo_$soBanca.txt";
            $atual = is_file($marcaBanca) ? (string)file_get_contents($marcaBanca) : '';
            if (!str_starts_with($atual, 'completo') || filemtime($marcaBanca) < time() - 86400) {
                $retomar = $atual !== '';
                $r = match ($soBanca) {
                    'cebraspe' => $servico->sincronizarCatalogo($log, 240, $retomar),
                    'fgv' => $servico->sincronizarFgv($log, 240, $retomar),
                    'fcc' => $servico->sincronizarAgregador('fcc', $log, 240, $retomar),
                };
                $completo = !in_array('tempo esgotado', $r['falhas'], true);
                file_put_contents($marcaBanca, ($completo ? 'completo' : 'parcial') . ' ' . date('c'));
                $log("catálogo $soBanca: " . json_encode(['eventos' => $r['eventos'], 'arquivos' => $r['arquivos'], 'falhas' => count($r['falhas']), 'completo' => $completo]));
            }
            $log("processamento $soBanca: " . json_encode($servico->processar(300, $log, 540, $soBanca)));
            break;
        }
        // Versões do catálogo: v2 trouxe os editais da Cebraspe; v3, a FGV; v4, a FCC pelo Estude Grátis.
        $versao = 'catalogo-v4';
        $atual = is_file($marca) ? (string)file_get_contents($marca) : '';
        if (!str_contains($atual, $versao) || filemtime($marca) < time() - 86400) {
            $retomar = str_contains($atual, $versao) || str_contains($atual, 'parcial');
            $r1 = $servico->sincronizarCatalogo($log, 200, $retomar);
            $r2 = $servico->sincronizarFgv($log, 200, $retomar);
            $r3 = $servico->sincronizarAgregador('fcc', $log, 200, $retomar);
            $completo = !in_array('tempo esgotado', array_merge($r1['falhas'], $r2['falhas'], $r3['falhas']), true);
            file_put_contents($marca, ($completo ? $versao : 'parcial') . ' ' . date('c'));
            $log('catálogo: ' . json_encode(['cebraspe' => [$r1['eventos'], $r1['arquivos'], count($r1['falhas'])], 'fgv' => [$r2['eventos'], $r2['arquivos'], count($r2['falhas'])], 'fcc' => [$r3['eventos'], $r3['arquivos'], count($r3['falhas'])], 'completo' => $completo]));
        }
        $log('processamento: ' . json_encode($servico->processar(300, $log, 520)));
        break;
    default:
        $log('resumo: ' . json_encode($repo->resumo(), JSON_UNESCAPED_UNICODE));
}
