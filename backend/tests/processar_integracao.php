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
    url text, tipo text, categoria text, descricao text, data_arquivo timestamptz, status text not null default 'pendente', pdf_status text not null default 'pendente',
    tentativas int not null default 0, pdf_tentativas int not null default 0, erro text, objeto text, deposito int, bytes bigint, sha256 text,
    paginas int, texto text, texto_gz bytea, texto_armazenado boolean not null default false, extraido_em timestamptz,
    questoes_status text, questoes smallint, questoes_tentativas smallint not null default 0, questoes_base text, gabarito_tentado_em timestamptz,
    unique (banca, evento, nome_arquivo))");
$db->execute("do \$\$ begin if not exists (select 1 from pg_roles where rolname = 'diztudo_api') then create role diztudo_api; end if; end \$\$");
$db->execute('create table diztudo.acervo_eventos (banca text, codigo text, id_evento text, nome text, nome_abreviado text, ano int, fase text, cargos jsonb,
    atualizado_em timestamptz default now(), primary key (banca, codigo))');
foreach (\DizTudo\Infra\Db\Migracao::comandos(file_get_contents(__DIR__ . '/../migrations/030_documentos_e_filas.sql')) as $c) $db->execute($c);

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
        $n = (string)preg_replace('/\?.*$/', '', substr($url, strrpos($url, '=') + 1));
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
// estado antigo copiado para as filas (o que a migração 020 faz com os dados que já existem)
$db->one('select diztudo.sincronizar_filas() as r');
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
$l = []; foreach ($db->query("select a.nome_arquivo, coalesce(t.situacao, 'ignorado') as status, case when d.id is not null then 'guardado' else p.situacao end as pdf_status,
    d.texto_armazenado, d.objeto, d.paginas, coalesce(t.erro, p.erro) as erro from diztudo.acervo_arquivos a left join diztudo.fila_texto t on t.arquivo_id = a.id
    left join diztudo.fila_pdf p on p.arquivo_id = a.id left join diztudo.documentos d on d.id = a.documento_id") as $x) $l[$x['nome_arquivo']] = $x;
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


// mesmo conteúdo em outro concurso: um documento só, sem gravar o PDF de novo; o texto já extraído é aproveitado
$antes = count($s3->objetos);
foreach (['copia-de-a.pdf'] as $n) $db->execute("insert into diztudo.acervo_arquivos (banca, evento, nome_arquivo, url, tipo, status, pdf_status) values ('fundatec', 'portal-2', ?, ?, 'prova_objetiva', 'pendente', 'pendente')", [$n, $base . 'a.pdf?x']);
$db->one('select diztudo.sincronizar_filas() as r');
$r3 = $serv->processar(50, fn($m) => null, 120, 'fundatec', 3);
$c = $db->one("select a.documento_id, (select documento_id from diztudo.acervo_arquivos where nome_arquivo = 'a.pdf') as doc_a, t.situacao from diztudo.acervo_arquivos a
    join diztudo.fila_texto t on t.arquivo_id = a.id where a.nome_arquivo = 'copia-de-a.pdf'");
confere($c['documento_id'] === $c['doc_a'] && $c['situacao'] === 'extraido' && count($s3->objetos) === $antes, 'mesmo sha256: liga ao documento existente, sem gravar de novo, texto aproveitado', json_encode([$c, $r3]));
// arquivo novo do catálogo entra nas filas pelo gravarEvento; já extraído não volta para a fila
$repo->gravarEvento(['codigo' => 'portal-3', 'id_evento' => '3', 'nome' => 'Concurso 3', 'nome_abreviado' => null, 'ano' => 2026, 'fase' => 'encerrado', 'cargos' => null],
    [['nome_arquivo' => 'nova.pdf', 'descricao' => 'Prova', 'tipo' => 'prova_objetiva', 'data_arquivo' => null, 'url' => $base . 'nova.pdf', 'status' => 'pendente', 'pdf_status' => 'pendente'],
     ['nome_arquivo' => 'resultado.pdf', 'descricao' => 'Resultado', 'tipo' => 'edital_outro', 'data_arquivo' => null, 'url' => $base . 'res.pdf', 'status' => 'ignorado', 'pdf_status' => 'ignorado']], 'fundatec');
$f = $db->one("select (select situacao from diztudo.fila_pdf p join diztudo.acervo_arquivos a on a.id = p.arquivo_id where a.nome_arquivo = 'nova.pdf') as pdf,
    (select situacao from diztudo.fila_texto p join diztudo.acervo_arquivos a on a.id = p.arquivo_id where a.nome_arquivo = 'nova.pdf') as txt,
    (select count(*) from diztudo.fila_pdf p join diztudo.acervo_arquivos a on a.id = p.arquivo_id where a.nome_arquivo = 'resultado.pdf') as ign");
confere([$f['pdf'], $f['txt'], (int)$f['ign']] === ['pendente', 'pendente', 0], 'catálogo: arquivo novo nas filas; o só de catálogo fica fora', json_encode($f));
// sincronização das colunas antigas não anda para trás: um arquivo já extraído nas filas não volta a pendente
$db->execute("update diztudo.acervo_arquivos set status = 'pendente', pdf_status = 'pendente' where nome_arquivo = 'a.pdf'");
$db->one('select diztudo.sincronizar_filas() as r');
$g = $db->one("select t.situacao from diztudo.fila_texto t join diztudo.acervo_arquivos a on a.id = t.arquivo_id where a.nome_arquivo = 'a.pdf'");
confere($g['situacao'] === 'extraido', 'sincronização: nunca volta de extraído para pendente');
// migração dos dados antigos: guardado e extraído com texto no armazenamento viram documento; o mesmo sha256 em dois arquivos é um documento
$db->execute("insert into diztudo.acervo_arquivos (banca, evento, nome_arquivo, url, tipo, status, pdf_status, objeto, deposito, bytes, sha256, paginas, texto_armazenado, extraido_em)
    values ('fgv', 'x', 'p1.pdf', 'u1', 'prova_objetiva', 'extraido', 'guardado', 'fgv/x/p1.pdf', 1, 100, 'shaX', 4, true, now()),
           ('fgv', 'y', 'p1.pdf', 'u2', 'edital_abertura', 'extraido', 'guardado', 'fgv/y/p1.pdf', 1, 100, 'shaX', 4, false, now())");
$db->one('select diztudo.sincronizar_filas() as r');
$h = $db->query("select a.evento, a.documento_id, d.objeto, d.texto_armazenado from diztudo.acervo_arquivos a join diztudo.documentos d on d.id = a.documento_id where a.banca = 'fgv' order by a.evento");
confere(count($h) === 2 && $h[0]['documento_id'] === $h[1]['documento_id'] && $h[0]['objeto'] === 'fgv/x/p1.pdf' && in_array($h[0]['texto_armazenado'], [true, 't', 1, '1'], true),
    'migração: mesmo sha256 é um documento, com o objeto que já tem o texto no armazenamento', json_encode($h));

// site oficial com a lista fora do ar: registra a falha e não derruba a tarefa (o agregador segue)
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
// site que embaralha o id da lista a cada leitura (IADES): o mesmo concurso não pode virar evento novo a cada execução
final class SiteDeIdInstavel implements ClienteOficial, \DizTudo\Infra\Oficial\ComIdInstavel
{
    public int $leitura = 0;
    public int $paginas = 0;
    public function listar(): array
    {
        $this->leitura++;   // id diferente a cada leitura, como no site
        return ["{$this->leitura}0281" => ['nome' => 'PM Concurso 2020', 'fase' => 'encerrado'], "{$this->leitura}0100" => ['nome' => 'Antigo 2015', 'fase' => 'encerrado'],
            "{$this->leitura}0999" => ['nome' => 'Sem arquivo ainda', 'fase' => 'novos']];
    }
    public function arquivos(string $id): array
    {
        $this->paginas++;
        $pasta = substr($id, -3);
        if ($pasta === '999') return [];
        $ano = $pasta === '100' ? '2015' : '2020';
        return [['nome_arquivo' => 'edital.pdf', 'tipo' => 'edital_abertura', 'url' => "https://www.iades.com.br/inscricao/upload/$pasta/edital.pdf", 'rotulo' => 'Edital normativo', 'data' => "$ano-11-13 00:00:00-03"],
            ['nome_arquivo' => 'prova.pdf', 'tipo' => 'prova_objetiva', 'url' => "https://www.iades.com.br/inscricao/upload/$pasta/prova.pdf", 'rotulo' => 'Prova', 'data' => "$ano-12-20 00:00:00-03"]];
    }
    public function chaveDaLista(string $nome): ?string { return (new \DizTudo\Infra\Iades\ClienteIades())->chaveDaLista($nome); }
    public function idEstavel(array $arquivos): ?string { return (new \DizTudo\Infra\Iades\ClienteIades())->idEstavel($arquivos); }
    public function atende(string $url): bool { return false; }
    public function baixar(string $url): array { return ['bytes' => '', 'tipo' => null]; }
}
$db->execute('create table if not exists diztudo.acervo_oficial_vistos (banca text not null, id_site text not null, motivo text, visto_em timestamptz not null default now(), primary key (banca, id_site))');
$instavel = new SiteDeIdInstavel();
$serv3 = new AcervoService(new ClienteCebraspe(), $repo, $pdfx, [], oficiais: ['iades' => $instavel]);
$r1 = $serv3->sincronizarOficial('iades', fn($m) => null, 60, true);
$r2 = $serv3->sincronizarOficial('iades', fn($m) => null, 60, true);    // nova leitura, ids novos: o gravado e o antigo não são relidos
$pag2 = $instavel->paginas;
$r3 = $serv3->sincronizarOficial('iades', fn($m) => null, 60, false);   // sem retomar: relê o concurso e grava no mesmo evento
confere([$r1['eventos'], $r2['eventos'], $r3['eventos'], $pag2, $instavel->paginas,
        array_column($db->query("select codigo from diztudo.acervo_eventos where banca = 'iades' order by codigo"), 'codigo'),
        (int)$db->one("select count(*) as n from diztudo.acervo_arquivos where banca = 'iades'")['n'],
        (int)$db->one("select count(*) as n from diztudo.acervo_oficial_vistos where banca = 'iades'")['n']]
    === [1, 0, 1, 4, 6, ['portal-281'], 2, 1], 'site com id instável: um evento por concurso (código pela pasta dos arquivos), sem reler o que já foi visto');
confere([$instavel->idEstavel([['url' => 'https://www.iades.com.br/inscricao/upload/7/a.pdf'], ['url' => 'https://www.iades.com.br/inscricao/upload/281/b.pdf'], ['url' => 'https://www.iades.com.br/inscricao/upload/281/c.pdf']]),
        $instavel->idEstavel([]), $instavel->chaveDaLista('  '), $instavel->chaveDaLista("PM  Concurso\n2020") === $instavel->chaveDaLista('pm concurso 2020')]
    === ['281', null, null, true], 'IADES: id fixo pela pasta com mais arquivos; chave da lista pelo nome');
$adm->execute('drop database processar_teste with (force)');
echo $falhas ? "\n$falhas de $total testes falharam\n" : "$total testes passaram\n";
exit($falhas ? 1 : 0);
