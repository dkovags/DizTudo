<?php
declare(strict_types=1);

// Teste ponta a ponta da API num Postgres LOCAL descartável (nunca no Neon de produção):
//   DIZTUDO_TESTE_DONO='postgresql://dono:senha@127.0.0.1:5432/diztudo_teste?sslmode=disable' php tests/integracao.php
// Monta as tabelas antigas (diztudo.estado com RLS forçado, neon_auth."user"), aplica as migrações 001 a 003,
// cria o papel diztudo_api e exercita a API como o navegador faria (cookie, X-DizTudo, origem).
require __DIR__ . '/../src/bootstrap.php';

use DizTudo\App;
use DizTudo\Application\Config;
use DizTudo\Http\Request;
use DizTudo\Http\Response;
use DizTudo\Infra\Ia\Modelo;
use DizTudo\Infra\Db\PdoDatabase;

$urlDono = getenv('DIZTUDO_TESTE_DONO') ?: exit("defina DIZTUDO_TESTE_DONO (Postgres local de teste)\n");
$u = parse_url($urlDono);
if (!in_array($u['host'] ?? '', ['127.0.0.1', 'localhost'], true)) exit("só roda em Postgres local\n");

$falhas = 0;
$total = 0;
function confere(bool $ok, string $nome, string $detalhe = ''): void
{
    global $falhas, $total;
    $total++;
    if (!$ok) {
        $falhas++;
        echo "FALHOU: $nome" . ($detalhe ? "\n  $detalhe" : '') . "\n";
    }
}

// ------------------------------------------------------------------ banco: estrutura antiga + migrações
$dono = new PdoDatabase($urlDono);
foreach ([
    'drop schema if exists diztudo cascade', 'drop schema if exists neon_auth cascade',
    "do \$\$ begin if exists (select 1 from pg_roles where rolname = 'diztudo_api') then
       execute 'drop owned by diztudo_api'; execute 'drop role diztudo_api'; end if; end \$\$",
    'create schema neon_auth',
    'create table neon_auth."user" (id uuid primary key, email text, name text)',
    'create schema diztudo',
    'create table diztudo.autorizados (email text)',
    'create table diztudo.estado (user_id text primary key, dados jsonb, provas jsonb, atualizado_em timestamptz)',
    'alter table diztudo.estado enable row level security', 'alter table diztudo.estado force row level security',
    "insert into neon_auth.\"user\" values ('2344df81-7da3-48a1-ace0-29f88b63e357', 'Dono@Exemplo.com', 'Dono')",
    "insert into diztudo.autorizados values ('convidado@exemplo.com')",
    "insert into diztudo.estado values ('2344df81-7da3-48a1-ace0-29f88b63e357',
       '{\"cargo\":\"Analista antigo\",\"banca\":\"cebraspe\",\"disc\":[],\"horas\":[4,2,2,2,2,2,4]}', '[]', now() - interval '1 hour')",
] as $sql) $dono->execute($sql);
foreach (['001_schema.sql', '002_estado_legado.sql'] as $m) {
    passthru(sprintf('DIZTUDO_DB_URL=%s php %s %s', escapeshellarg($urlDono), escapeshellarg(__DIR__ . '/../bin/migrar.php'),
        escapeshellarg(__DIR__ . "/../migrations/$m")), $rc);
    confere($rc === 0, "migração $m");
}
$dono->execute("create role diztudo_api login password 'api'");
passthru(sprintf('DIZTUDO_DB_URL=%s php %s %s', escapeshellarg($urlDono), escapeshellarg(__DIR__ . '/../bin/migrar.php'),
    escapeshellarg(__DIR__ . '/../migrations/003_papel_api.sql')), $rc);
confere($rc === 0, 'migração 003_papel_api.sql');

passthru(sprintf('DIZTUDO_DB_URL=%s php %s %s', escapeshellarg($urlDono), escapeshellarg(__DIR__ . '/../bin/migrar.php'),
    escapeshellarg(__DIR__ . '/../migrations/004_acervo.sql')), $rc);
confere($rc === 0, 'migração 004_acervo.sql');
passthru(sprintf('DIZTUDO_DB_URL=%s php %s %s', escapeshellarg($urlDono), escapeshellarg(__DIR__ . '/../bin/migrar.php'),
    escapeshellarg(__DIR__ . '/../migrations/005_acervo_pdfs.sql')), $rc);
confere($rc === 0, 'migração 005_acervo_pdfs.sql');
foreach (['006_acervo_armazenamentos.sql', '007_acervo_depositos_e_texto_compactado.sql', '008_acervo_organizadora.sql', '009_acervo_questoes.sql', '010_acervo_itens.sql'] as $m) {
    passthru(sprintf('DIZTUDO_DB_URL=%s php %s %s', escapeshellarg($urlDono), escapeshellarg(__DIR__ . '/../bin/migrar.php'),
        escapeshellarg(__DIR__ . "/../migrations/$m")), $rc);
    confere($rc === 0, "migração $m");
}

$urlApi = preg_replace('#//[^@]+@#', '//diztudo_api:api@', $urlDono);
$api = new PdoDatabase($urlApi);

// o papel da API não enxerga o que não é dele
foreach (['select * from neon_auth."user"', 'select * from diztudo.estado', 'insert into diztudo.autorizados values (\'x@y.z\')'] as $sql) {
    try { $api->execute($sql); confere(false, "papel da API não pode: $sql"); }
    catch (\Throwable) { confere(true, ''); }
}

// ------------------------------------------------------------------ API em processo, como o navegador a chama
final class ModeloFalso implements Modelo
{
    public array $pedidos = [];
    public function enviar(string $prompt): array
    {
        $this->pedidos[] = $prompt;
        return ['texto' => str_contains($prompt, 'JSON') ? "Aqui está:\n```json\n{\"ok\":true}\n```" : 'Explicação simples.', 'entrada' => 10, 'saida' => 5];
    }
}
$modelo = new ModeloFalso();
$config = new Config(['app' => ['ambiente' => 'dev', 'base_path' => '/api/diztudo', 'url_frontend' => 'https://pessoal.kovags.com/diztudo/',
    'origens' => ['https://pessoal.kovags.com'], 'dono_email' => 'dono@exemplo.com'], 'ia' => ['limite_diario' => 2]]);
$app = new App($config, $api, $modelo);
$semIa = new App($config, $api);

$ORIGEM = 'https://pessoal.kovags.com';
function chamar(App $app, string $m, string $c, ?string $corpo = null, array $cab = [], array $cookies = []): Response
{
    global $ORIGEM;
    $cab = array_change_key_case($cab + ['origin' => $ORIGEM, 'x-diztudo' => '1', 'content-type' => 'application/json']);
    $cab = array_filter($cab, fn($v) => $v !== null);
    return $app->tratar(new Request($m, $c, [], $cab, $cookies, $corpo ?? '', '127.0.0.1'));
}
function cookieDe(Response $r): array
{
    foreach ($r->cookies as $c) if (preg_match('/^diztudo_sessao=([^;]+)/', $c, $m)) return ['diztudo_sessao' => $m[1]];
    return [];
}
$corpo = fn(Response $r) => json_decode($r->corpo, true);
$espera = function (int $status, Response $r, string $nome) {
    confere($r->status === $status, $nome, "esperado $status, veio {$r->status}: " . substr($r->corpo, 0, 300));
};

$espera(200, chamar($app, 'GET', '/saude'), 'saúde');
$espera(401, chamar($app, 'GET', '/estado'), 'sem sessão');
$espera(403, chamar($app, 'POST', '/auth/dev', '{"email":"ninguem@exemplo.com"}'), 'e-mail sem acesso não entra');
$espera(403, chamar($app, 'POST', '/auth/dev', '{"email":"dono@exemplo.com"}', ['x-diztudo' => null]), 'escrita sem X-DizTudo (CSRF)');
$espera(403, chamar($app, 'POST', '/auth/dev', '{"email":"dono@exemplo.com"}', ['origin' => 'https://malicioso.example']), 'escrita de outra origem (CSRF)');

$r = chamar($app, 'POST', '/auth/dev', '{"email":"Dono@Exemplo.com"}');
$espera(200, $r, 'login dev do dono');
$sessao = cookieDe($r);
confere(str_contains($r->cookies[0] ?? '', 'HttpOnly') && str_contains($r->cookies[0], 'Path=/api/diztudo'), 'cookie HttpOnly no caminho da API');
$token = $sessao['diztudo_sessao'] ?? '';
$guardado = $dono->one('select token_hash from diztudo.sessoes limit 1');
confere($guardado && $guardado['token_hash'] === hash('sha256', $token), 'banco guarda só o sha256 do token');

$r = chamar($app, 'GET', '/eu', null, [], $sessao);
$espera(200, $r, 'quem sou eu');
confere(($corpo($r)['admin'] ?? null) === true && ($corpo($r)['ia'] ?? null) === true, 'dono é admin e a IA aparece ligada');
confere(($corpo(chamar($semIa, 'GET', '/eu', null, [], $sessao))['ia'] ?? null) === false, 'sem chave, a IA aparece desligada');

// virada: o estado antigo vem na primeira carga
$r = chamar($app, 'GET', '/estado', null, [], $sessao);
$espera(200, $r, 'carrega o estado');
confere(($corpo($r)['dados']['cargo'] ?? '') === 'Analista antigo' && $corpo($r)['versao'] === 0, 'traz o estado da versão anterior');
$e = json_decode($r->corpo);
confere(is_object($e->dados) && is_array($e->provas), 'dados como objeto e provas como lista');

$novo = '{"cargo":"Analista novo","banca":"cebraspe","disc":[],"horas":[4,2,2,2,2,2,4],"prof":{},"done":{}}';
$r = chamar($app, 'PUT', '/estado/dados', $novo, [], $sessao);
$espera(200, $r, 'grava os dados');
confere(($corpo($r)['versao'] ?? 0) === 1, 'versão sobe a cada gravação');
$espera(422, chamar($app, 'PUT', '/estado/dados', '{"horas":[1,2]}', [], $sessao), 'dados inválidos são recusados');
$espera(400, chamar($app, 'PUT', '/estado/dados', '{x', [], $sessao), 'JSON quebrado');
$espera(200, chamar($app, 'PUT', '/estado/provas', '[{"id":"g1","tipo":"gab","nome":"G","resp":{"1":"C"}}]', [], $sessao), 'grava as provas');
$e = json_decode(chamar($app, 'GET', '/estado', null, [], $sessao)->corpo);
confere($e->dados->cargo === 'Analista novo' && $e->provas[0]->resp->{'1'} === 'C' && is_object($e->dados->prof), 'lê o que gravou ({} continua {})');

// versão antiga usada depois da API (mais nova): volta a valer; antes disso, a da API vale
$dono->execute("update diztudo.estado set dados = '{\"cargo\":\"Antigo mais novo\"}', atualizado_em = now() + interval '1 minute'");
confere(json_decode(chamar($app, 'GET', '/estado', null, [], $sessao)->corpo)->dados->cargo === 'Antigo mais novo', 'versão anterior mais nova prevalece');
chamar($app, 'PUT', '/estado/dados', $novo, [], $sessao);
$dono->execute("update diztudo.estado set atualizado_em = now() - interval '1 day'");
confere(json_decode(chamar($app, 'GET', '/estado', null, [], $sessao)->corpo)->dados->cargo === 'Analista novo', 'gravação da API não é desfeita pela versão anterior');

// cada um só vê o seu
$conv = cookieDe(chamar($app, 'POST', '/auth/dev', '{"email":"convidado@exemplo.com"}'));
$r = chamar($app, 'GET', '/estado', null, [], $conv);
confere(($corpo($r)['dados'] ?? null) === [] && ($corpo(chamar($app, 'GET', '/eu', null, [], $conv))['admin'] ?? true) === false, 'convidado começa vazio e não é admin');
$dono->execute("delete from diztudo.autorizados where email = 'convidado@exemplo.com'");
$espera(401, chamar($app, 'GET', '/estado', null, [], $conv), 'acesso retirado derruba a sessão');

// IA: chave só no servidor, JSON extraído, limite diário
$r = chamar($app, 'POST', '/ia', '{"prompt":"Responda em JSON","json":true}', [], $sessao);
$espera(200, $r, 'IA devolve JSON');
confere(($corpo($r)['valor']['ok'] ?? null) === true && ($corpo($r)['restantes'] ?? null) === 1, 'JSON extraído e pedidos restantes');
$r = chamar($app, 'POST', '/ia', '{"prompt":"Explique"}', [], $sessao);
confere(($corpo($r)['texto'] ?? '') === 'Explicação simples.', 'IA devolve texto');
$espera(429, chamar($app, 'POST', '/ia', '{"prompt":"De novo"}', [], $sessao), 'limite diário da IA');
$espera(503, chamar($semIa, 'POST', '/ia', '{"prompt":"x"}', [], $sessao), 'sem chave a IA responde 503');
$espera(401, chamar($app, 'POST', '/ia', '{"prompt":"x"}'), 'IA exige sessão');

// sair apaga a sessão
$espera(204, chamar($app, 'POST', '/auth/sair', null, [], $sessao), 'sair');
$espera(401, chamar($app, 'GET', '/eu', null, [], $sessao), 'sessão encerrada');

// CORS
$r = chamar($app, 'OPTIONS', '/estado/dados');
confere($r->status === 204 && ($r->cabecalhos['Access-Control-Allow-Origin'] ?? '') === $ORIGEM
    && str_contains($r->cabecalhos['Access-Control-Allow-Headers'] ?? '', 'X-DizTudo'), 'preflight do CORS');
$espera(403, chamar($app, 'OPTIONS', '/estado/dados', null, ['origin' => 'https://malicioso.example']), 'preflight de outra origem');

// acervo: catálogo idempotente, fila de extração e texto gravado (com o papel da API)
$acervo = new DizTudo\Repository\AcervoRepository($api);
$ev = ['codigo' => 'TST_23', 'id_evento' => 2019, 'nome' => 'TRIBUNAL SUPERIOR DO TRABALHO', 'nome_abreviado' => 'TST 23', 'ano' => 2023, 'fase' => 'encerrado', 'cargos' => [['area' => 'CARGO 1']]];
$arqs = [
    ['nome_arquivo' => 'P1.PDF', 'descricao' => 'PROVA OBJETIVA', 'tipo' => 'prova_objetiva', 'data_arquivo' => '2024-02-19 15:10:00-03', 'url' => 'https://cdn.cebraspe.org.br/concursos/TST_23/arquivos/P1.PDF', 'status' => 'pendente', 'pdf_status' => 'pendente'],
    ['nome_arquivo' => 'G1.PDF', 'descricao' => 'GABARITO DEFINITIVO', 'tipo' => 'gabarito_definitivo', 'data_arquivo' => null, 'url' => 'https://cdn.cebraspe.org.br/concursos/TST_23/arquivos/G1.PDF', 'status' => 'pendente', 'pdf_status' => 'pendente'],
    ['nome_arquivo' => 'E1.PDF', 'descricao' => 'Edital', 'tipo' => 'outro', 'data_arquivo' => null, 'url' => 'https://cdn.cebraspe.org.br/concursos/TST_23/arquivos/E1.PDF', 'status' => 'ignorado', 'pdf_status' => 'pendente'],
];
$acervo->gravarEvento($ev, $arqs);
$p = $acervo->pendentes(10, []);
confere(count($p) === 2 && $p[0]['nome_arquivo'] === 'P1.PDF', 'fila de extração começa pelas provas objetivas');
$acervo->gravarTexto((string)$p[0]['id'], 'Texto da prova', 3, 1234, str_repeat('a', 64));
$acervo->gravarEvento($ev, $arqs);
$r = $dono->one("select id, status, texto from diztudo.acervo_arquivos where nome_arquivo = 'P1.PDF'");
confere($r['status'] === 'extraido' && $r['texto'] === null && $acervo->texto((string)$r['id']) === 'Texto da prova', 'atualizar o catálogo não apaga o texto extraído (guardado compactado)');
confere(isset($acervo->atualizadosDesde(1)['TST_23']), 'catálogo retoma de onde parou');
$acervo->registrarFalha((string)$p[1]['id'], 'x'); $acervo->registrarFalha((string)$p[1]['id'], 'x'); $acervo->registrarFalha((string)$p[1]['id'], 'x');
confere(($dono->one("select status from diztudo.acervo_arquivos where nome_arquivo = 'G1.PDF'")['status'] ?? '') === 'falhou', 'três falhas tiram o arquivo da fila');
confere(count($acervo->pendentes(10, ['cebraspe'])) === 3, 'com armazenamento, todos os PDFs (inclusive editais) entram na fila');
$acervo->gravarPdf((string)$p[0]['id'], 'cebraspe/TST_23/P1.PDF', 1234, str_repeat('a', 64));
$dono->execute("insert into diztudo.acervo_eventos (banca, codigo) values ('fcc', 'p1'), ('fcc', 'p2')");
$dono->execute("insert into diztudo.acervo_arquivos (banca, evento, nome_arquivo, tipo, url, status, pdf_status, objeto, bytes, sha256, texto)
  values ('fcc', 'p1', 'edital.pdf', 'edital_abertura', 'https://www.estudegratis.com.br/images/provas/edital.pdf', 'extraido', 'guardado', 'fcc/p1/edital.pdf', 10, 'x', 'Edital'),
         ('fcc', 'p2', 'edital.pdf', 'edital_abertura', 'https://www.estudegratis.com.br/images/provas/edital.pdf', 'pendente', 'pendente', null, null, null, null)");
$id2 = $dono->one("select id from diztudo.acervo_arquivos where evento = 'p2'")['id'];
$acervo->reaproveitar((string)$id2, 'https://www.estudegratis.com.br/images/provas/edital.pdf');
$r2 = $dono->one("select status, pdf_status, objeto, texto from diztudo.acervo_arquivos where evento = 'p2'");
confere($r2['pdf_status'] === 'guardado' && $r2['objeto'] === 'fcc/p1/edital.pdf' && $r2['texto'] === 'Edital' && $r2['status'] === 'extraido', 'edital repetido no agregador é aproveitado sem baixar de novo');
confere($acervo->compactarAntigos(10) === 2 && $acervo->texto((string)$id2) === 'Edital'
    && $dono->one("select count(*) as n from diztudo.acervo_arquivos where texto is not null")['n'] == 0, 'textos antigos convertidos para o formato compactado');
$dono->execute("update diztudo.acervo_arquivos set deposito = 2 where objeto = 'fcc/p1/edital.pdf'");
confere($acervo->bytesGuardados('fcc', 2) === 10 && $acervo->bytesGuardados('fcc', 1) === 0, 'espaço usado contado por depósito');
$dono->execute("insert into diztudo.acervo_eventos (banca, codigo) values ('fcc', 'p3')");
$dono->execute("insert into diztudo.acervo_arquivos (banca, evento, nome_arquivo, tipo, url, status, pdf_status) values
  ('fcc', 'p3', 'a.pdf', 'prova_objetiva', 'https://www.estudegratis.com.br/images/provas/a.pdf', 'pendente', 'pendente'),
  ('fcc', 'p3', 'b.pdf', 'prova_objetiva', 'https://www.estudegratis.com.br/images/provas/b.pdf', 'pendente', 'pendente')");
$fila = array_column($acervo->pendentes(10, ['cebraspe', 'fcc']), 'banca');
confere(count(array_unique(array_slice($fila, 0, 2))) === 2, 'fila reveza entre as bancas');
$dono->execute("delete from diztudo.acervo_eventos where codigo = 'p3'");
confere($acervo->bytesGuardados('cebraspe') === 1234 && count($acervo->pendentes(10, ['cebraspe'])) === 2 && count($acervo->pendentes(10, ['fgv'])) === 0, 'PDF guardado sai da fila e conta no espaço usado (por banca)');

// consulta do acervo pela interface: abertos (edital sem prova aplicada) e realizados (com caderno de prova)
$dono->execute("insert into diztudo.acervo_eventos (banca, codigo, nome, ano, fase) values
  ('cebraspe', 'TJ_26', 'Tribunal de Justiça do Ceará', extract(year from now())::int, 'inscricoes-abertas'),
  ('quadrix', '1-crea', 'Conselho Regional de Engenharia', 2025, 'encerrado')");
$dono->execute("insert into diztudo.acervo_arquivos (banca, evento, nome_arquivo, descricao, tipo, url, status, pdf_status, texto) values
  ('cebraspe', 'TJ_26', 'ed.pdf', 'Edital de abertura', 'edital_abertura', 'https://cdn.cebraspe.org.br/concursos/TJ_26/ed.pdf', 'extraido', 'guardado', 'CONTEÚDO PROGRAMÁTICO: Direito Civil'),
  ('quadrix', '1-crea', 'p.zip', 'Provas aplicadas – Analista Técnico', 'prova_objetiva', 'https://anexos-r2.selecao.net.br/uploads/1/p.zip', 'extraido', 'guardado', null)");
$s2 = cookieDe(chamar($app, 'POST', '/auth/dev', '{"email":"dono@exemplo.com"}'));
$consulta = fn(array $q) => $app->tratar(new Request('GET', '/acervo/concursos', $q, ['origin' => $ORIGEM], $s2, '', '127.0.0.1'));
$r = $consulta(['situacao' => 'abertos']);
$ab = json_decode($r->corpo, true);
confere($r->status === 200 && array_column($ab['itens'], 'codigo') === ['TJ_26'] && $ab['itens'][0]['edital'] !== null, 'busca de concursos abertos traz o edital com texto');
$re = json_decode($consulta(['situacao' => 'realizados', 'banca' => 'quadrix', 'cargo' => 'analista tecnico'])->corpo, true);
confere(array_column($re['itens'], 'codigo') === ['1-crea'] && $re['itens'][0]['cargos'] === ['Analista Técnico'], 'realizados filtrados por banca e cargo, sem acento');
confere(!in_array('TJ_26', array_column(json_decode($consulta(['situacao' => 'realizados', 'orgao' => 'tribunal'])->corpo, true)['itens'], 'codigo'), true), 'concurso sem prova aplicada não aparece em realizados');
$espera(422, $consulta(['situacao' => 'todos']), 'situação inválida');
$ed = json_decode($app->tratar(new Request('GET', '/acervo/editais/' . $ab['itens'][0]['edital'], [], ['origin' => $ORIGEM], $s2, '', '127.0.0.1'))->corpo, true);
confere(($ed['texto'] ?? '') === 'CONTEÚDO PROGRAMÁTICO: Direito Civil', 'texto do edital para a extração');
$espera(404, $app->tratar(new Request('GET', '/acervo/editais/999999', [], ['origin' => $ORIGEM], $s2, '', '127.0.0.1')), 'edital inexistente');
$espera(401, $app->tratar(new Request('GET', '/acervo/concursos', [], ['origin' => $ORIGEM], [], '', '127.0.0.1')), 'consulta do acervo exige sessão');

// questões: separar e classificar com a IA (dublê), sem repetir a mesma questão de dois cadernos do mesmo concurso
final class ModeloClassificador implements Modelo
{
    public int $pedidos = 0;
    public function enviar(string $prompt): array
    {
        $this->pedidos++;
        preg_match_all('/^(\d+)\) /m', $prompt, $m);
        $r = array_map(fn($n) => ['n' => (int)$n, 'd' => (int)$n % 2 ? 'por' : 'con', 'a' => (int)$n % 2 ? 'p09' : 'c02'], $m[1]);
        return ['texto' => json_encode($r), 'entrada' => 1, 'saida' => 1];
    }
}
$itens = implode("\n\n", array_map(fn($n) => "$n Afirmação número $n sobre o tema " . str_repeat('x', $n), range(1, 12)));
$dono->execute("insert into diztudo.acervo_eventos (banca, codigo, nome, ano) values ('cebraspe', 'Q_25', 'Concurso Q', 2025)");
foreach (['q1.pdf', 'q2.pdf'] as $arq) {
    $dono->execute("insert into diztudo.acervo_arquivos (banca, evento, nome_arquivo, tipo, url, status, pdf_status) values ('cebraspe', 'Q_25', ?, 'prova_objetiva', ?, 'extraido', 'guardado')",
        [$arq, "https://cdn.cebraspe.org.br/Q/$arq"]);
    $acervo->gravarTexto((string)$dono->one('select id from diztudo.acervo_arquivos where nome_arquivo = ?', [$arq])['id'], "Julgue os itens a seguir.\n\n$itens", 1, 1, str_repeat('b', 64));
}
$dono->execute("update diztudo.acervo_arquivos set questoes_status = 'ignorar' where evento <> 'Q_25'");
$mc = new ModeloClassificador();
$cls = new DizTudo\Application\ClassificacaoService(new DizTudo\Repository\QuestoesRepository($api), $acervo, $mc, 10);
$rc = $cls->processar(fn($m) => null);
confere($rc['cadernos'] === 2 && $rc['questoes'] === 24 && $mc->pedidos === 1, 'dois cadernos classificados com um pedido só (o segundo repete as questões do primeiro)');
$inc = json_decode($app->tratar(new Request('GET', '/acervo/incidencia', ['banca' => 'cebraspe', 'anos' => '5'], ['origin' => $ORIGEM], $s2, '', '127.0.0.1'))->corpo, true);
confere($inc['questoes'] === 12 && $inc['cadernos'] === 2 && $inc['linhas'][0]['n'] === 6 && $inc['linhas'][0]['nomeAssunto'] !== null, 'incidência conta cada questão uma vez, com nome do assunto');
confere(json_decode($app->tratar(new Request('GET', '/acervo/incidencia', ['banca' => 'cebraspe', 'anos' => '1'], ['origin' => $ORIGEM], $s2, '', '127.0.0.1'))->corpo, true)['questoes'] === 0, 'período curto exclui concursos antigos');
$dono->execute("insert into diztudo.acervo_uso_ia (dia, pedidos) values (current_date, 10) on conflict (dia) do update set pedidos = 10");
$dono->execute("update diztudo.acervo_arquivos set questoes_status = null where evento = 'Q_25'");
confere($cls->processar(fn($m) => null)['motivo'] === 'limite diário' || $mc->pedidos === 1, 'limite diário de pedidos respeitado');

// caderno de questões reais: texto e gabarito das questões do piloto, famílias de questões parecidas entre concursos
$dono->execute("update diztudo.acervo_arquivos set questoes_status = 'ignorar' where questoes_status is null");
$itensRepo = new DizTudo\Repository\ItensRepository($api);
$cls2 = new DizTudo\Application\ClassificacaoService(new DizTudo\Repository\QuestoesRepository($api), $acervo, new ModeloClassificador(), 100, $itensRepo);
$frases = fn(string $v) => implode("\n\n", array_map(fn($n) => "$n " . ($n % 2 ? "A crase é obrigatória antes de palavra feminina determinada pelo artigo, como na frase número $n $v." : "O mandado de segurança protege direito líquido e certo não amparado por habeas corpus, item $n $v."), range(1, 12)));
foreach (['R_23' => 2023, 'R_24' => 2024, 'R_25' => 2025] as $ev => $ano) {
    $dono->execute("insert into diztudo.acervo_eventos (banca, codigo, nome, ano) values ('cebraspe', ?, ?, ?)", [$ev, "Concurso $ev", $ano]);
    $dono->execute("insert into diztudo.acervo_arquivos (banca, evento, nome_arquivo, descricao, tipo, url, status, pdf_status) values
      ('cebraspe', ?, 'p.pdf', 'CADERNO – CONHECIMENTOS BÁSICOS – CARGO 1', 'prova_objetiva', ?, 'extraido', 'guardado'),
      ('cebraspe', ?, 'g.pdf', 'GABARITO DEFINITIVO – CONHECIMENTOS BÁSICOS – CARGO 1', 'gabarito_definitivo', ?, 'extraido', 'guardado')",
      [$ev, "https://cdn.cebraspe.org.br/$ev/p.pdf", $ev, "https://cdn.cebraspe.org.br/$ev/g.pdf"]);
    $ids = $dono->query("select id, tipo from diztudo.acervo_arquivos where evento = ? order by tipo", [$ev]);
    foreach ($ids as $l) $acervo->gravarTexto((string)$l['id'], $l['tipo'] === 'prova_objetiva' ? "Julgue os itens a seguir.\n\n" . $frases($ano === 2025 ? 'novo' : 'igual')
        : "CARGO 1\nItem 1 2 3 4 5 6 7 8 9 10 11 12\nGabarito C E C E C E C E C E C E", 1, 1, str_repeat('c', 64));
}
$rc2 = $cls2->processar(fn($m) => null);
$fam = $dono->one("select count(distinct familia) as f, count(*) as n, count(*) filter (where gabarito is not null) as g from diztudo.acervo_itens");
confere($rc2['cadernos'] === 3 && (int)$fam['n'] === 36 && (int)$fam['g'] === 36, 'questões do piloto guardadas com texto e gabarito pareado');
confere((int)$fam['f'] === 12, 'questões parecidas de concursos diferentes caem na mesma família');
$cad = json_decode($app->tratar(new Request('GET', '/acervo/caderno', ['banca' => 'cebraspe', 'disciplina' => 'por', 'n' => '5', 'criterio' => 'recorrentes'], ['origin' => $ORIGEM], $s2, '', '127.0.0.1'))->corpo, true);
confere(count($cad['questoes']) === 5 && $cad['questoes'][0]['vezes'] === 3 && $cad['questoes'][0]['ano'] === 2025 && $cad['questoes'][0]['tipo'] === 'CE'
    && in_array($cad['questoes'][0]['gabarito'], ['C', 'E'], true) && str_contains((string)$cad['questoes'][0]['outras'], 'Concurso R_2'), 'caderno: uma por família, a mais recente, com quantas vezes foi cobrada e onde');
$cad2 = json_decode($app->tratar(new Request('GET', '/acervo/caderno', ['banca' => 'cebraspe', 'disciplina' => 'por', 'anos' => '1'], ['origin' => $ORIGEM], $s2, '', '127.0.0.1'))->corpo, true);
confere($cad2['questoes'] === [], 'caderno respeita o período');
$espera(422, $app->tratar(new Request('GET', '/acervo/caderno', ['banca' => 'cebraspe', 'disciplina' => 'inf'], ['origin' => $ORIGEM], $s2, '', '127.0.0.1')), 'caderno só para disciplinas do piloto');

echo $falhas ? "\n$falhas de $total testes falharam\n" : "$total testes passaram\n";
exit($falhas ? 1 : 0);
