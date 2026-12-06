<?php
declare(strict_types=1);

// Processamento da fila em lotes (AcervoService::processar) num Postgres LOCAL descartável:
//   DIZTUDO_TESTE_PG='postgresql://postgres@127.0.0.1:5433' php tests/processar_integracao.php
// Usa um site oficial falso (endereços com "#", baixados pelo cliente) e um armazenamento falso; extrai com o pdftotext.
require __DIR__ . '/../src/bootstrap.php';

use DizTudo\Application\AcervoService;
use DizTudo\Infra\Cebraspe\ClienteCebraspe;
use DizTudo\Infra\Db\PdoDatabase;
use DizTudo\Infra\Oficial\ClienteOficial;
use DizTudo\Infra\Pdf\ExtratorPdf;
use DizTudo\Repository\AcervoRepository;

$url = getenv('DIZTUDO_TESTE_PG') ?: exit("defina DIZTUDO_TESTE_PG (Postgres local de teste)\n");
if (!in_array(parse_url($url, PHP_URL_HOST), ['127.0.0.1', 'localhost'], true)) exit("só roda em Postgres local\n");
$falhas = 0; $total = 0;
function confere(bool $ok, string $nome, string $detalhe = ''): void { global $falhas, $total; $total++; if (!$ok) { $falhas++; echo "FALHOU: $nome" . ($detalhe ? "\n  $detalhe" : '') . "\n"; } }

$adm = new PdoDatabase(rtrim($url, '/') . '/postgres?sslmode=disable');
$adm->execute('drop database if exists processar_teste');
$adm->execute('create database processar_teste');
$db = new PdoDatabase(rtrim($url, '/') . '/processar_teste?sslmode=disable');
$db->execute('create schema diztudo');
$db->execute("create table diztudo.acervo_arquivos (id bigserial primary key, banca text not null, evento text not null, nome_arquivo text not null,
    url text, tipo text, data_arquivo timestamptz, status text not null default 'pendente', pdf_status text not null default 'pendente',
    tentativas int not null default 0, pdf_tentativas int not null default 0, erro text, objeto text, deposito int, bytes bigint, sha256 text,
    paginas int, texto text, texto_gz bytea, texto_armazenado boolean not null default false, extraido_em timestamptz)");

/** PDF mínimo com uma linha de texto. */
function pdf(string $texto): string
{
    $conteudo = "BT /F1 12 Tf 40 700 Td ($texto) Tj ET";
    $objs = ['<< /Type /Catalog /Pages 2 0 R >>', '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
        '<< /Length ' . strlen($conteudo) . " >>\nstream\n$conteudo\nendstream", '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>'];
    $s = "%PDF-1.4\n"; $pos = [];
    foreach ($objs as $i => $o) { $pos[] = strlen($s); $s .= ($i + 1) . " 0 obj\n$o\nendobj\n"; }
    $x = strlen($s);
    $s .= "xref\n0 " . (count($objs) + 1) . "\n0000000000 65535 f \n";
    foreach ($pos as $p) $s .= sprintf("%010d 00000 n \n", $p);
    return $s . "trailer\n<< /Size " . (count($objs) + 1) . " /Root 1 0 R >>\nstartxref\n$x\n%%EOF\n";
}

final class SiteFalso implements ClienteOficial
{
    public int $baixados = 0;
    public function listar(): array { return []; }
    public function arquivos(string $id): array { return []; }
    public function atende(string $url): bool { return str_contains($url, 'provas_anteriores_action.php'); }
    public function baixar(string $url): array
    {
        $this->baixados++;
        $n = substr($url, strrpos($url, '=') + 1);
        if (str_starts_with($n, 'quebrado')) throw new \RuntimeException('download falhou (404)');
        if (str_starts_with($n, 'html')) return ['bytes' => '<html>erro</html>', 'tipo' => null];
        return ['bytes' => pdf("Prova $n - Questao 1 Julgue o item a seguir conforme a Constituicao Federal de 1988"), 'tipo' => null];
    }
}
final class S3Falso
{
    public array $objetos = [];
    public int $lotes = 0;
    public function guardar(string $o, string $c, string $t = 'application/pdf'): void { $this->objetos[$o] = $c; }
    public function guardarVarios(array $l, int $s = 6): array { $this->lotes++; $r = []; foreach ($l as $o => [$c]) { $this->objetos[$o] = $c; $r[$o] = true; } return $r; }
    public function ler(string $o): string { return $this->objetos[$o] ?? throw new \RuntimeException('não há'); }
}

$base = 'https://www.fundatec.org.br/portal/concursos/provas_anteriores_action.php#nome_prova=';
foreach (['a.pdf', 'b.pdf', 'c.pdf', 'd.pdf', 'e.pdf', 'f.pdf', 'g.pdf', 'quebrado.pdf', 'html.pdf'] as $i => $n) {
    $db->execute("insert into diztudo.acervo_arquivos (banca, evento, nome_arquivo, url, tipo, status) values ('fundatec', 'portal-1', ?, ?, ?, ?)",
        [$n, $base . $n, $i === 6 ? 'edital_outro' : 'prova_objetiva', $i === 6 ? 'ignorado' : 'pendente']);
}
$repo = new AcervoRepository($db);
$s3 = new S3Falso();
$repo->usarArmazenamento(['fundatec' => [1 => $s3]], true);
$site = new SiteFalso();
$pdfx = ExtratorPdf::doServidor();
confere($pdfx->disponivel(), 'pdftotext disponível no ambiente de teste');
$serv = new AcervoService(new ClienteCebraspe(), $repo, $pdfx, ['fundatec' => [1 => $s3]], oficiais: ['fundatec' => $site]);
$r = $serv->processar(50, fn($m) => null, 120, 'fundatec', 3);

confere([$r['pdfs'], $r['textos'], $r['falhas']] === [7, 6, 2], 'contagem: 7 PDFs, 6 textos, 2 falhas', json_encode($r));
confere(isset($r['tempos']['baixar'], $r['tempos']['guardar'], $r['tempos']['extrair'], $r['tempos']['banco']), 'tempos por etapa no resultado');
$l = []; foreach ($db->query('select nome_arquivo, status, pdf_status, texto_armazenado, objeto, paginas, erro from diztudo.acervo_arquivos') as $x) $l[$x['nome_arquivo']] = $x;
confere($l['a.pdf']['status'] === 'extraido' && $l['a.pdf']['pdf_status'] === 'guardado' && in_array($l['a.pdf']['texto_armazenado'], [true, 't', 1, '1'], true)
    && $l['a.pdf']['objeto'] === 'fundatec/portal-1/a.pdf' && (int)$l['a.pdf']['paginas'] === 1, 'arquivo bom: PDF e texto no armazenamento, marcado em lote', json_encode($l['a.pdf']));
confere($l['g.pdf']['status'] === 'ignorado' && $l['g.pdf']['pdf_status'] === 'guardado', 'arquivo só de catálogo: guarda o PDF e não extrai');
confere($l['quebrado.pdf']['pdf_status'] === 'pendente' && $l['quebrado.pdf']['status'] === 'pendente' && str_contains((string)$l['quebrado.pdf']['erro'], '404'), 'falha de download: fica pendente com o erro');
confere(str_contains((string)$l['html.pdf']['erro'], 'não é um PDF'), 'conteúdo que não é PDF: recusado');
confere(isset($s3->objetos['fundatec/portal-1/a.pdf'], $s3->objetos['fundatec/portal-1/a.pdf.txt.gz'])
    && str_contains((string)gzdecode($s3->objetos['fundatec/portal-1/a.pdf.txt.gz']), 'Prova a.pdf'), 'objetos do PDF e do texto no depósito');
confere($s3->lotes >= 4, 'gravação no armazenamento em lotes (PDFs e textos)', (string)$s3->lotes);
$r2 = $serv->processar(50, fn($m) => null, 120, 'fundatec', 3);
confere($r2['pdfs'] === 0 && $r2['textos'] === 0 && $r2['falhas'] === 2, 'segunda rodada: só os que falharam voltam', json_encode($r2));


// site oficial com a lista fora do ar: registra a falha e não derruba a tarefa (o agregador segue)
$db->execute('create table diztudo.acervo_eventos (banca text, codigo text, atualizado_em timestamptz default now(), primary key (banca, codigo))');
final class SiteForaDoAr implements ClienteOficial
{
    public function listar(): array { throw new \RuntimeException('AOCP respondeu 403'); }
    public function arquivos(string $id): array { return []; }
    public function atende(string $url): bool { return false; }
    public function baixar(string $url): array { return ['bytes' => '', 'tipo' => null]; }
}
$serv2 = new AcervoService(new ClienteCebraspe(), $repo, $pdfx, [], oficiais: ['aocp' => new SiteForaDoAr()]);
$logs = [];
$ro = $serv2->sincronizarOficial('aocp', function ($m) use (&$logs) { $logs[] = $m; }, 60, true);
confere($ro['eventos'] === 0 && str_contains(implode(' ', $ro['falhas']), '403') && str_contains(implode(' ', $logs), 'lista do site oficial'), 'lista do site oficial fora do ar: falha registrada, sem derrubar a tarefa', json_encode($ro));
$adm->execute('drop database processar_teste with (force)');
echo $falhas ? "\n$falhas de $total testes falharam\n" : "$total testes passaram\n";
exit($falhas ? 1 : 0);
