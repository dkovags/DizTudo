<?php
declare(strict_types=1);

// Questões distribuídas por base, com Postgres local: um banco central e duas bases da mesma banca (principal com
// janela de 10 anos e auxiliar). Cobre gravação na base certa, resumo de incidência (com a view materializada),
// famílias entre bases e o resumo delas no central, caderno, gabarito, taxonomia, estrutura do edital e a rotação
// (copiar, conferir, apagar).
//   DIZTUDO_TESTE_PG='postgresql://postgres@127.0.0.1:5433' php tests/bases_integracao.php
// Usa (e recria) os bancos central, base_a e base_b nesse servidor.
require __DIR__ . '/../src/bootstrap.php';

use DizTudo\Application\BasesService;
use DizTudo\Application\CadernoService;
use DizTudo\Infra\Db\BasesQuestoes;
use DizTudo\Infra\Db\Migracao;
use DizTudo\Infra\Db\PdoDatabase;
use DizTudo\Repository\ItensRepository;
use DizTudo\Repository\QuestoesRepository;

$pg = getenv('DIZTUDO_TESTE_PG') ?: exit("defina DIZTUDO_TESTE_PG (Postgres local de teste)\n");
$falhas = 0;
$total = 0;
function ok(bool $c, string $nome, string $det = ''): void { global $falhas, $total; $total++; if (!$c) { $falhas++; echo "FALHOU: $nome" . ($det ? "\n  $det" : '') . "\n"; } }
function igual2(mixed $a, mixed $b, string $nome): void { ok($a === $b, $nome, 'esperado ' . json_encode($b, JSON_UNESCAPED_UNICODE) . "\n  obtido   " . json_encode($a, JSON_UNESCAPED_UNICODE)); }

$adm = new PdoDatabase("$pg/postgres?sslmode=disable");
foreach (['central', 'base_a', 'base_b'] as $d) { $adm->execute("drop database if exists $d with (force)"); $adm->execute("create database $d"); }
if (!$adm->one("select 1 as x from pg_roles where rolname = 'diztudo_api'")) $adm->execute('create role diztudo_api');
$central = new PdoDatabase("$pg/central?sslmode=disable");
$a = new PdoDatabase("$pg/base_a?sslmode=disable");
$b = new PdoDatabase("$pg/base_b?sslmode=disable");
$aplicar = fn($db, string $arq) => array_map(fn($c) => $db->execute($c), Migracao::comandos(file_get_contents(__DIR__ . "/../migrations/$arq")));

// banco central mínimo (as tabelas que as questões usam) + migrações 014 a 018
foreach (["create schema diztudo",
    "create table diztudo.acervo_eventos (banca text, codigo text, nome text, nome_abreviado text, cargos text, ano int, primary key (banca, codigo))",
    "create table diztudo.acervo_arquivos (id bigint primary key, banca text, evento text, tipo text, categoria text, descricao text, status text,
        questoes_status text, questoes smallint, questoes_tentativas smallint not null default 0, gabarito_tentado_em timestamptz,
        nome_arquivo text, url text, pdf_status text, pdf_tentativas int default 0, tentativas int default 0, erro text, objeto text, deposito smallint,
        bytes bigint, sha256 text, paginas int, texto text, texto_gz bytea, texto_armazenado boolean not null default false, extraido_em timestamptz,
        data_arquivo timestamptz)",
    "create table diztudo.acervo_uso_ia (dia date primary key, pedidos int not null default 0)"] as $sql) $central->execute($sql);
foreach (['014_questoes_bases.sql', '015_taxonomia_e_editais.sql', '016_familias_e_resumos.sql', '017_orgaos_e_concursos.sql', '018_orgao_apelidos.sql', '021_estrutura_editais.sql', '025_incidencia_por_concurso.sql', '028_views_resumo.sql', '030_documentos_e_filas.sql', '031_separacao_das_questoes.sql'] as $m) $aplicar($central, $m);
$central->execute("update diztudo.questoes_bases set situacao = 'cheia' where id not in ('cebraspe', 'cebraspe_antigas')");
foreach ([$a, $b] as $base) foreach (['bancas/001_questoes.sql', 'bancas/002_bloco.sql', 'bancas/003_cadernos_e_questoes.sql', 'bancas/004_gabarito_valido.sql', 'bancas/005_concurso_e_busca.sql', 'bancas/006_gabarito_preliminar_e_discursivas.sql', 'bancas/007_formato_nivel_modelo.sql', 'bancas/008_gabaritos.sql', 'bancas/009_classificacoes.sql', 'bancas/010_remove_colunas_antigas.sql'] as $m) $aplicar($base, $m);

$conexoes = ['cebraspe' => $a, 'cebraspe_antigas' => $b];
$registro = fn() => $central->query('select id, bancas, papel, janela_anos, ano_inicio, ano_fim, situacao from diztudo.questoes_bases');
$bases = new BasesQuestoes($registro, fn(string $id) => $conexoes[$id] ?? null, 2026);
$qr = new QuestoesRepository($central, $bases);
$ir = new ItensRepository($central, $bases);

igual2($bases->paraGravar('cebraspe', 2020)[0] ?? null, 'cebraspe', 'roteamento: 2020 na principal (janela de 10 anos)');
igual2($bases->paraGravar('cebraspe', 2016)[0] ?? null, 'cebraspe_antigas', 'roteamento: 2016 na auxiliar');
igual2($bases->paraGravar('fgv', 2024), null, 'roteamento: banca sem base configurada fica de fora');

// concursos: 2016 (auxiliar), 2017 e 2024 (principal); o central dá o número de cada um
$ev = [];
foreach ([['E16', 2016, 'TRF 2016'], ['E17', 2017, 'STF 2017'], ['E24', 2024, 'STJ 2024']] as [$cod, $ano, $nome]) {
    $ev[$cod] = (int)$central->one("insert into diztudo.acervo_eventos (banca, codigo, nome, ano) values ('cebraspe', ?, ?, ?) returning id", [$cod, $nome, $ano])['id'];
    // cada evento é o próprio concurso (número igual ao do evento, para simplificar as consultas do teste)
    $central->execute("insert into diztudo.concursos (id, banca, ano, nome, chave) values (?, 'cebraspe', ?, ?, ?)", [$ev[$cod], $ano, $nome, 'e:' . $ev[$cod]]);
    $central->execute('update diztudo.acervo_eventos set concurso_id = ? where id = ?', [$ev[$cod], $ev[$cod]]);
}
$enun = ['Acerca dos direitos fundamentais, a liberdade de expressão admite censura prévia em casos excepcionais previstos em lei',
         'O princípio da legalidade administrativa impõe que o administrador só pode agir conforme autorização legal expressa',
         'A crase é obrigatória antes de palavras masculinas quando houver a preposição a seguida de artigo definido'];
$caderno = function (int $id, string $cod, int $ano, array $variacao) use ($central, $qr, $ir, $bases, $enun, $ev) {
    $central->execute("insert into diztudo.acervo_arquivos (id, banca, evento, tipo, categoria, descricao, status) values (?, 'cebraspe', ?, 'prova_objetiva', 'prova', 'Caderno', 'extraido')", [$id, $cod]);
    $c = ['id' => $id, 'banca' => 'cebraspe', 'evento' => $cod, 'evento_id' => $ev[$cod], 'concurso_id' => $ev[$cod], 'ano' => $ano, 'descricao' => 'Caderno'];
    [$baseId, $base] = $bases->paraGravar('cebraspe', $ano);
    $qs = [];
    foreach ([['con', 'c01'], ['adm', 'a01'], ['por', 'p01']] as $k => [$d, $as]) $qs[] = ['n' => $k + 1, 'hash' => "h$cod$k", 'disciplina' => $d, 'assunto' => $as,
        'enunciado' => $enun[$k] . $variacao[$k], 'alternativas' => [], 'contexto' => null, 'base' => $k === 2 ? 'Texto-base comum sobre crase' : '', 'gabarito' => 'C',
        'bloco' => $k === 1 ? 'especificos' : 'basicos'];
    $qr->gravar($c, $qs, $baseId, $base);
    return [$baseId, $ir->gravar($c, $qs, $base)];
};
igual2($caderno(1, 'E16', 2016, ['', '', '']), ['cebraspe_antigas', 3], 'caderno de 2016 gravado na auxiliar, 3 questões com texto');
igual2($caderno(2, 'E17', 2017, [' em situações de guerra', ' e regulamentos', ''])[0], 'cebraspe', 'caderno de 2017 gravado na principal');
$caderno(3, 'E24', 2024, [' conforme a Constituição', '', ' femininas e masculinas']);
// mesma questão em outro caderno do mesmo concurso (outro cargo): classificação sim, texto não se repete
igual2($caderno(4, 'E24', 2024, [' conforme a Constituição', '', ' femininas e masculinas'])[1], 0, 'texto da questão uma vez por concurso');
// outro EVENTO do mesmo concurso (no agregador, cada cargo é um evento): o texto também não se repete
$central->execute("insert into diztudo.acervo_arquivos (id, banca, evento, tipo, categoria, descricao, status) values (5, 'cebraspe', 'E24B', 'prova_objetiva', 'prova', 'Caderno', 'extraido')");
$c5 = ['id' => 5, 'banca' => 'cebraspe', 'evento' => 'E24B', 'evento_id' => 999, 'concurso_id' => $ev['E24'], 'ano' => 2024, 'descricao' => 'Caderno',
    'data_prova' => '2024-05-12', 'cargo_id' => 7];
$q5 = [['n' => 1, 'hash' => 'hE240', 'disciplina' => 'con', 'assunto' => 'c01', 'enunciado' => $enun[0] . ' conforme a Constituição', 'alternativas' => [], 'contexto' => null, 'base' => '', 'gabarito' => 'C']];
$qr->gravar($c5, $q5, 'cebraspe', $a);
igual2($ir->gravar($c5, $q5, $a), 0, 'texto da questão uma vez por concurso, mesmo vindo de outro evento');
igual2($a->one('select concurso_id, data_prova::text as d, cargo_id, length(taxonomia_versao) as v from diztudo.cadernos where arquivo_id = 5'),
    ['concurso_id' => (string)$ev['E24'], 'd' => '2024-05-12', 'cargo_id' => '7', 'v' => '12'], 'caderno com concurso, data da prova, cargo e versão da taxonomia');
$a->execute('delete from diztudo.cadernos where arquivo_id = 5');
$central->execute('delete from diztudo.acervo_arquivos where id = 5');
$qr->gravar(['id' => 4, 'banca' => 'cebraspe', 'evento' => 'E24', 'evento_id' => $ev['E24'], 'concurso_id' => $ev['E24'], 'ano' => 2024, 'descricao' => 'Caderno'],
    array_map(fn($k) => ['n' => $k + 1, 'hash' => "hE24$k", 'disciplina' => [['con'], ['adm'], ['por']][$k][0], 'assunto' => ['c01', 'a01', 'p01'][$k], 'bloco' => $k === 1 ? 'especificos' : 'basicos'], [0, 1, 2]), 'cebraspe', $a);
igual2($a->one("select diztudo.busca('Á crase, é: ÓTIMA!', '[\"Certo\", \"Errado\"]'::jsonb) as b")['b'], 'a crase e otima certo errado', 'busca: texto normalizado pela função da base');

// gabarito preliminar: a resposta provisória é trocada pela do definitivo, e a diferença fica registrada
$ir->definirGabarito('3', [2 => ['gabarito' => 'B', 'gabarito_fonte' => 'preliminar', 'gabarito_preliminar' => 'B']], 'cebraspe');
$ir->definirGabarito('3', [2 => ['gabarito' => 'X', 'gabarito_fonte' => 'definitivo', 'gabarito_preliminar' => 'B']], 'cebraspe');
igual2($a->one("select g.resposta, g.fonte, g.preliminar, g.alterada::text as alterada from diztudo.gabarito_vigente g join diztudo.questoes q on q.id = g.questao_id
    where q.arquivo_id = 3 and q.numero = 2"), ['resposta' => 'X', 'fonte' => 'definitivo', 'preliminar' => 'B', 'alterada' => 'true'], 'gabarito: preliminar B, anulada no definitivo (X)');
igual2([(int)$a->one("select count(*) as n from diztudo.gabarito_preliminar")['n'], (int)$a->one("select count(*) as n from diztudo.gabarito_definitivo")['n']], [1, 1],
    'gabarito: cada fonte na sua tabela');
try { $a->execute("insert into diztudo.gabarito_preliminar (questao_id, resposta) select id, 'X' from diztudo.questoes where arquivo_id = 3 and numero = 1"); ok(false, 'preliminar não aceita X'); }
catch (\Throwable) { ok(true, 'preliminar não aceita X'); }
try { $a->execute("insert into diztudo.gabarito_definitivo (questao_id, resposta) select id, null from diztudo.questoes where arquivo_id = 3 and numero = 1"); ok(false, 'definitivo não aceita nulo'); }
catch (\Throwable) { ok(true, 'definitivo não aceita nulo'); }
$a->execute("update diztudo.questoes set tipo = 'certo_errado' where arquivo_id = 3 and numero = 1");
try { $a->execute("insert into diztudo.gabarito_definitivo (questao_id, resposta) select id, 'A' from diztudo.questoes where arquivo_id = 3 and numero = 1"); ok(false, 'certo/errado não aceita A'); }
catch (\Throwable) { ok(true, 'certo/errado não aceita A'); }
$a->execute("update diztudo.questoes set tipo = null where arquivo_id = 3 and numero = 1");
$central->execute("update diztudo.fila_questoes set gabarito_tentado_em = null where arquivo_id = 3");
$a->query("select diztudo.gravar_gabarito(t.questao_id, 'definitivo', 'C') from diztudo.questoes_texto t join diztudo.questoes q on q.id = t.questao_id where q.arquivo_id = 3 and q.numero = 2");

// discursivas: gravação, uma vez por concurso, padrão de resposta ligado pelo número
$dr = new \DizTudo\Repository\DiscursivasRepository();
$prova = ['id' => 60, 'banca' => 'cebraspe', 'concurso_id' => $ev['E24'], 'evento_id' => $ev['E24'], 'ano' => 2024, 'data_prova' => '2024-05-12'];
$itensD = [['n' => 1, 'tipo' => 'redacao', 'enunciado' => 'Redija um texto dissertativo sobre o controle externo da administração pública.', 'linhas' => 30, 'disciplina' => 'adm'],
           ['n' => 2, 'tipo' => 'questao', 'enunciado' => 'Discorra sobre o controle de constitucionalidade difuso.', 'disciplina' => 'con'],
           ['n' => 3, 'tipo' => 'invalido', 'enunciado' => 'ignorada']];
igual2($dr->gravar($prova, $itensD, $a), 2, 'discursivas gravadas (tipo inválido fica de fora)');
igual2($dr->gravar(['id' => 61] + $prova, $itensD, $a), 0, 'discursiva igual em outro caderno do mesmo concurso não se repete');
igual2($dr->definirPadrao($a, $ev['E24'], '62', [1 => 'Espera-se que o candidato aborde o TCU e o controle parlamentar.']), 1, 'padrão de resposta ligado à discursiva');
igual2(array_map(fn($l) => [$l['tipo'], $l['linhas'] !== null ? (int)$l['linhas'] : null, $l['padrao'] !== null], $dr->listar($a, 'cebraspe', null)),
    [['redacao', 30, true], ['questao', null, false]], 'discursivas listadas com o padrão');

igual2((int)$a->one('select count(*) as n from diztudo.questoes_texto')['n'], 6, 'principal com 6 textos (2017 e 2024)');
igual2((int)$a->one('select count(*) as n from diztudo.questoes')['n'], 9, 'principal com 9 questões classificadas (2 cadernos de 2024)');
igual2((int)$b->one('select count(*) as n from diztudo.questoes_texto')['n'], 3, 'auxiliar com 3 textos (2016)');
$fam = fn($db, $cod, $d) => $db->one('select t.familia from diztudo.questoes_texto t join diztudo.questoes q on q.id = t.questao_id
    join diztudo.classificacoes k on k.questao_id = q.id where q.concurso_id = ? and k.disciplina = ?', [$ev[$cod], $d])['familia'] ?? null;
ok($fam($a, 'E17', 'con') !== null && $fam($a, 'E17', 'con') === $fam($b, 'E16', 'con'), 'família entre bases: questão de 2017 parecida com a de 2016 na mesma família');
ok($fam($a, 'E24', 'con') === $fam($b, 'E16', 'con'), 'família: 2024 também na mesma família');
ok($fam($a, 'E24', 'con') !== $fam($a, 'E24', 'adm'), 'famílias diferentes para disciplinas diferentes');
$fcon = $fam($a, 'E24', 'con');
$famC = $central->one('select concursos, rep_base, rep_ano, disciplina from diztudo.familias where id = ?', [$fcon]);
igual2([(int)$famC['concursos'], $famC['rep_base'], (int)$famC['rep_ano'], $famC['disciplina']], [3, 'cebraspe', 2024, 'con'], 'resumo da família no central: 3 concursos, representante de 2024');

// incidência por cargo: o caderno 3 (E24) com um cargo do catálogo; resumo por cargo no central
$central->execute("insert into diztudo.cargos (evento_id, nome, chave, origem) values (?, 'Técnico Judiciário', 'tecnico judiciario', 'catalogo')", [$ev['E24']]);
$cargoE24 = (int)$central->one("select id from diztudo.cargos where chave = 'tecnico judiciario'")['id'];
$a->execute('update diztudo.cadernos set cargo_id = ? where arquivo_id = 3', [$cargoE24]);
$qr->gravarResumoCargo($central, 'cebraspe', $ev['E24'], 2024, $qr->resumoPorCargo($a, $ev['E24']));
igual2((int)$central->one("select coalesce(sum(questoes), 0) as n from diztudo.acervo_incidencia_cargo where cargo_chave = 'tecnico judiciario'")['n'], 3, 'resumo por cargo gravado na classificação');
$qr->atualizarResumos();
$inc = $qr->incidencia('cebraspe', null, null);
igual2([$inc['questoes'], $inc['concursos'], $inc['cadernos'], $inc['anos']], [9, 3, 4, [2016, 2024]], 'incidência pelo resumo do central');
igual2($qr->incidencia('cebraspe', 2020, 'con')['questoes'], 1, 'incidência filtrada por ano e disciplina');
igual2($central->one("select cargo_nome, questoes, concursos from diztudo.mv_incidencia_cargo where cargo_chave = 'tecnico judiciario' and disciplina = 'adm'"),
    ['cargo_nome' => 'Técnico Judiciário', 'questoes' => '1', 'concursos' => '1'], 'view por cargo');
igual2((int)$central->one("select sum(concursos) as n from diztudo.mv_incidencia_orgao where disciplina = 'con'")['n'], 3, 'view por órgão (concursos sem órgão no grupo 0)');
igual2($inc['blocos'], [['bloco' => 'basicos', 'n' => 6], ['bloco' => 'especificos', 'n' => 3]], 'incidência por bloco (view materializada)');
igual2($qr->incidencia('cebraspe', null, null, 'especificos')['linhas'][0]['disciplina'] ?? null, 'adm', 'incidência filtrada por bloco');
igual2(array_map(fn($x) => round($x, 2), $qr->pesosAssuntos('cebraspe', 'por', null)), ['p01' => 1.0], 'pesos dos assuntos pela view materializada');
igual2($central->one("select base as questoes_base from diztudo.fila_questoes where arquivo_id = 1")["questoes_base"], 'cebraspe_antigas', 'central sabe a base de cada caderno');

$cand = $ir->candidatas('cebraspe', 'con', null, null, 10);
igual2([count($cand), $cand[0]['freq'] ?? null, $cand[0]['ano'] ?? null, str_starts_with($cand[0]['id'] ?? '', 'cebraspe:')], [1, 3, 2024, true], 'candidatas pelo central: uma por família, 3 concursos, a mais recente');
igual2($ir->candidatas('cebraspe', 'con', null, 2017, 10)[0]['freq'] ?? null, 2, 'candidatas: frequência no período (2017 e 2024)');
$cad = (new CadernoService($ir, $qr))->montar(['banca' => 'cebraspe', 'disciplina' => 'con', 'assunto' => null, 'desde' => null, 'n' => 5, 'criterio' => 'recorrentes']);
$q0 = $cad['questoes'][0] ?? [];
ok(($q0['vezes'] ?? 0) === 3 && ($q0['concurso'] ?? '') === 'STJ 2024' && str_contains((string)($q0['outras'] ?? ''), 'TRF 2016'), 'caderno: concurso e onde mais foi cobrada (pelo central)', json_encode($q0, JSON_UNESCAPED_UNICODE));
$cadP = (new CadernoService($ir, $qr))->montar(['banca' => 'cebraspe', 'disciplina' => 'por', 'assunto' => null, 'desde' => null, 'n' => 5, 'criterio' => 'assuntos']);
ok(($cadP['questoes'][0]['base'] ?? '') === 'Texto-base comum sobre crase', 'caderno: texto-base vem da base da questão');

// gabarito em base: sem gabarito, a família perde a representante; com gabarito, volta
foreach (['gabarito_definitivo', 'gabarito_preliminar', 'gabarito_sem_indicacao'] as $tab) {
    $a->execute("delete from diztudo.$tab g using diztudo.questoes q where q.id = g.questao_id and q.concurso_id = ?", [$ev['E24']]);
}
$sg = $ir->semGabarito(10);
igual2(array_map(fn($l) => [(int)$l['id'], $l['questoes_base']], $sg), [[3, 'cebraspe']], 'sem gabarito: caderno e base');
$ir->definirGabarito('3', [1 => 'E', 2 => 'C'], 'cebraspe');
igual2((int)$a->one("select count(*) as n from diztudo.gabarito_vigente g join diztudo.questoes q on q.id = g.questao_id where q.concurso_id = ?", [$ev['E24']])['n'], 2, 'gabarito gravado na base');
igual2((int)$central->one('select rep_ano from diztudo.familias where id = ?', [$fcon])['rep_ano'], 2024, 'representante refeita depois do gabarito');

// taxonomia e estrutura do edital no central
$tx = new \DizTudo\Repository\TaxonomiaRepository($central);
[$dTx, $aTx] = $tx->carregar();
ok(count($dTx) === count(\DizTudo\Domain\RegrasQuestoes::DISCIPLINAS) && isset($aTx['por']['p09']), 'taxonomia carregada do banco');
$central->execute("insert into diztudo.acervo_arquivos (id, banca, evento, tipo, categoria, status) values (90, 'cebraspe', 'E24', 'edital_abertura', 'edital', 'extraido')");
$er = new \DizTudo\Repository\EditaisRepository($central);
$estr = \DizTudo\Domain\RegrasEdital::estrutura(['cargo' => 'Analista Judiciário', 'disciplinas' => [
    ['nome' => 'Língua Portuguesa', 'bloco' => 'basicos', 'questoes' => 20, 'topicos' => ['Crase']],
    ['nome' => 'Noções de Direito Administrativo', 'bloco' => 'especificos', 'questoes' => 30, 'topicos' => ['Atos', 'Licitações']]]], $tx->paraReconhecer());
$er->gravar('90', $estr);
$er->gravar('90', $estr);
$lida = $er->buscar('90', 'analista judiciario');
igual2([count($lida['blocos']), $lida['blocos'][1]['conteudos'][0]['disciplina'], (int)$central->one('select count(*) as n from diztudo.edital_blocos')['n']], [2, 'adm', 2],
    'estrutura do edital gravada, reconhecida e lida pela chave do cargo');
$ligado = $central->one("select c.evento_id, k.origem, k.nome from diztudo.edital_cargos c join diztudo.cargos k on k.id = c.cargo_id where c.arquivo_id = 90");
// o mesmo PDF em outro concurso (outro arquivo, mesmo documento) usa a estrutura já gravada; documento diferente, não
$central->execute("insert into diztudo.documentos (id, sha256, banca, objeto) values (9001, 'sha-edital-90', 'cebraspe', 'cebraspe/e90.pdf'), (9002, 'sha-edital-92', 'cebraspe', 'cebraspe/e92.pdf')");
$central->execute("update diztudo.acervo_arquivos set documento_id = 9001 where id = 90");
$central->execute("insert into diztudo.acervo_arquivos (id, banca, evento, tipo, categoria, status, documento_id) values
  (91, 'cebraspe', 'E24B', 'edital_abertura', 'edital', 'extraido', 9001), (92, 'cebraspe', 'E24B', 'edital_abertura', 'edital', 'extraido', 9002),
  (93, 'cebraspe', 'E24B', 'edital_abertura', 'edital', 'extraido', null)");
igual2([count($er->buscar('91', 'Analista Judiciário')['blocos'] ?? []), $er->buscar('92', 'Analista Judiciário'), $er->buscar('93', 'Analista Judiciário'), $er->buscar('91', 'Outro Cargo')],
    [2, null, null, null], 'estrutura do edital vale para os outros arquivos do mesmo documento');
$central->execute('delete from diztudo.acervo_arquivos where id in (91, 92, 93)');
$central->execute('update diztudo.acervo_arquivos set documento_id = null where id = 90');
$central->execute('delete from diztudo.documentos where id in (9001, 9002)');
igual2([(int)($ligado['evento_id'] ?? 0), $ligado['origem'] ?? null, $ligado['nome'] ?? null], [$ev['E24'], 'edital', 'Analista Judiciário'], 'edital ligado ao concurso e ao cargo');
igual2($central->query("select texto, disciplina, assunto from diztudo.edital_topicos order by id"), [
    ['texto' => 'Crase', 'disciplina' => 'por', 'assunto' => 'p09'], ['texto' => 'Atos', 'disciplina' => null, 'assunto' => null],
    ['texto' => 'Licitações', 'disciplina' => null, 'assunto' => null]], 'tópicos do edital com o assunto reconhecido (só quando há certeza)');

// extração em massa: um pedido por edital, todos os cargos, comuns uma vez só
$respostaIa = json_encode(['dataProva' => '2025-03-16', 'comuns' => [['nome' => 'Língua Portuguesa', 'bloco' => 'basicos', 'questoes' => 15,
    'topicos' => ['Concordância verbal e nominal', 'Emprego do sinal indicativo de crase']]],
    'cargos' => [['cargo' => 'Técnico Judiciário - Área Administrativa', 'disciplinas' => [['nome' => 'Direito Administrativo', 'bloco' => 'especificos', 'questoes' => 20,
        'topicos' => ['Atos administrativos', 'Lei nº 8.112/1990']]]],
        ['cargo' => 'Analista Judiciário - Área Judiciária', 'disciplinas' => [['nome' => 'Direito Constitucional', 'bloco' => 'especificos', 'topicos' => ['Controle de constitucionalidade']]]],
        ['cargo' => 'Técnico Judiciário - Área Administrativa', 'disciplinas' => [['nome' => 'Repetido']]]]], JSON_UNESCAPED_UNICODE);
$ia = new class($respostaIa) implements \DizTudo\Infra\Ia\Modelo {
    public int $pedidos = 0;
    public function __construct(private string $r) {}
    public function enviar(string $prompt): array { $this->pedidos++; return ['texto' => "```json\n{$this->r}\n```", 'entrada' => 1, 'saida' => 1]; }
};
$central->execute("insert into diztudo.acervo_arquivos (id, banca, evento, tipo, categoria, status, texto) values
    (91, 'cebraspe', 'E24', 'edital_abertura', 'edital', 'extraido', ?), (92, 'cebraspe', 'E17', 'edital_abertura', 'edital', 'extraido', 'curto')", [str_repeat('Conteúdo programático. ', 300)]);
$central->execute("select diztudo.sincronizar_filas()");   // as filas leem o estado das colunas antigas, como na implantação
$svc = new \DizTudo\Application\EstruturaEditaisService($er, new \DizTudo\Repository\AcervoRepository($central), $ia, $tx->paraReconhecer(), 60);
$rEd = $svc->processar(fn() => null);
igual2([$rEd['editais'], $rEd['cargos'], $rEd['sem_estrutura'], $rEd['falhas'], $ia->pedidos], [1, 2, 1, 0, 1], 'extração em massa: 2 cargos de um edital, edital curto sem pedido');
$tec = $er->buscar('91', 'Técnico Judiciário - Área Administrativa');
igual2([count($tec['blocos'] ?? []), $tec['blocos'][0]['conteudos'][0]['disciplina'] ?? null, $tec['blocos'][1]['conteudos'][0]['disciplina'] ?? null], [2, 'por', 'adm'],
    'extração em massa: comuns + as do cargo');
igual2($central->one("select data_prova::text as d, cargos::text as cargos from diztudo.edital_extracoes where arquivo_id = 91"), ['d' => '2025-03-16', 'cargos' => '2'], 'extração registrada com a data da prova');
igual2((int)$central->one("select count(*) as n from diztudo.edital_topicos where assunto in ('p07', 'p09', 'a04', 'a05', 'c13')")['n'], 8, 'tópicos ligados aos assuntos (comuns em cada cargo; 1 do edital anterior)');
igual2($svc->processar(fn() => null)['motivo'], 'fila vazia', 'extração em massa: não repete');

// migração 046: mudança de data e retificação do edital normativo saem do catálogo; data da prova lida sem IA
$central->execute("insert into diztudo.acervo_arquivos (id, banca, evento, tipo, categoria, descricao, nome_arquivo, data_arquivo, status, pdf_status) values
    (93, 'cebraspe', 'E24', 'edital_outro', 'edital', 'Comunicado - Alteração de data', 'c.pdf', '2025-02-20', 'ignorado', 'ignorado'),
    (94, 'cebraspe', 'E24', 'edital_outro', 'edital', 'Edital nº 7 - Retificação do resultado final nas provas objetivas', 'r.pdf', '2025-05-01', 'ignorado', 'ignorado')");
$aplicar($central, '046_retificacoes_e_datas_da_prova.sql');
igual2($central->query("select a.id, a.tipo, p.situacao as pdf, t.situacao as texto from diztudo.acervo_arquivos a
        left join diztudo.fila_pdf p on p.arquivo_id = a.id left join diztudo.fila_texto t on t.arquivo_id = a.id where a.id in (93, 94) order by a.id"),
    [['id' => '93', 'tipo' => 'edital_retificacao', 'pdf' => 'pendente', 'texto' => 'pendente'], ['id' => '94', 'tipo' => 'edital_outro', 'pdf' => null, 'texto' => null]],
    'migração 046: mudança de data vira retificação e entra nas filas; retificação de resultado fica no catálogo');
$central->execute("update diztudo.acervo_arquivos set data_arquivo = '2025-01-10', texto = ? where id = 91",
    [str_repeat('Conteúdo programático. ', 300) . "\nANEXO I – CRONOGRAMA\nAplicação das provas objetivas 16/3/2025\nDivulgação do gabarito 18/3/2025"]);
$central->execute("update diztudo.acervo_arquivos set texto = 'torna pública a alteração da data de aplicação das provas objetivas, de 16 de março para 30 de março de 2025.' where id = 93");
$central->execute("update diztudo.fila_texto set situacao = 'extraido' where arquivo_id = 93");
$dps = new \DizTudo\Application\DatasProvaService($er, new \DizTudo\Repository\AcervoRepository($central));
$rDp = $dps->processar(fn() => null);
igual2([$rDp['lidos'], $rDp['com_data'], $rDp['falhas']], [4, 2, 0], 'datas da prova: abertura e retificações lidas, duas com data');
igual2($central->query('select arquivo_id, data_prova::text as d from diztudo.edital_datas where data_prova is not null order by arquivo_id'),
    [['arquivo_id' => '91', 'd' => '2025-03-16'], ['arquivo_id' => '93', 'd' => '2025-03-30']], 'datas da prova: cronograma do edital e nova data da retificação');
igual2($central->one('select data_prova::text as d from diztudo.concursos where id = ?', [$ev['E24']])['d'] ?? null, '2025-03-30',
    'datas da prova: o concurso fica com a data do documento publicado por último');
igual2($dps->processar(fn() => null)['motivo'], 'fila vazia', 'datas da prova: cada edital é lido uma vez');
$qr->atualizarResumos();
igual2($central->one("select editais, cargos from diztudo.mv_edital_disciplinas where disciplina = 'por'"), ['editais' => '2', 'cargos' => '3'], 'view do que os editais pedem por disciplina');
igual2((int)$central->one("select topicos from diztudo.mv_edital_assuntos where disciplina = 'por' and assunto = 'p09'")['topicos'], 3, 'view dos tópicos dos editais por assunto');
$rs = new \DizTudo\Repository\ResumosRepository($central);
$ed = $rs->consultar(\DizTudo\Domain\RegrasConsultaAcervo::filtrosResumo('editais', []));
$porEd = array_values(array_filter($ed['linhas'], fn($l) => $l['disciplina'] === 'por'));
igual2([$porEd[0]['editais'] ?? null, $porEd[0]['cargos'] ?? null], [2, 3], 'rota de resumo: o que os editais pedem (por disciplina)');
$edA = $rs->consultar(\DizTudo\Domain\RegrasConsultaAcervo::filtrosResumo('editais', ['disciplina' => 'por']));
igual2(array_column(array_filter($edA['linhas'], fn($l) => $l['assunto'] === 'p09'), 'topicos'), [3], 'rota de resumo: assuntos de uma disciplina nos editais');
$lc = $rs->consultar(\DizTudo\Domain\RegrasConsultaAcervo::filtrosResumo('cargos', ['busca' => 'judici']));
igual2(array_column($lc['lista'], 'chave'), ['tecnico judiciario'], 'rota de resumo: lista de cargos com busca');
$pc = $rs->consultar(\DizTudo\Domain\RegrasConsultaAcervo::filtrosResumo('cargos', ['cargo' => 'tecnico judiciario']));
igual2([$pc['cargo']['chave'], $pc['questoes'] > 0, $pc['linhas'] !== []], ['tecnico judiciario', true, true], 'rota de resumo: incidência de um cargo');
$lo = $rs->consultar(\DizTudo\Domain\RegrasConsultaAcervo::filtrosResumo('orgaos', []));
igual2($lo['lista'] !== [] && $lo['lista'][0]['questoes'] > 0, true, 'rota de resumo: lista de órgãos com questões');
$po = $rs->consultar(\DizTudo\Domain\RegrasConsultaAcervo::filtrosResumo('orgaos', ['orgao' => (string)$lo['lista'][0]['id']]));
igual2($po['questoes'], $lo['lista'][0]['questoes'], 'rota de resumo: incidência de um órgão soma o mesmo da lista');


// rotação: em 2027, o concurso de 2017 sai da janela e vai para a auxiliar
$bases27 = new BasesQuestoes($registro, fn(string $id) => $conexoes[$id] ?? null, 2027);
$famAntes = $fam($a, 'E17', 'con');
$rot = (new BasesService($central, $bases27, 2027))->rotacionar(fn() => null);
igual2([$rot['concursos'], $rot['questoes'], $rot['itens'], $rot['falhas']], [1, 3, 3, []], 'rotação: um concurso movido');
igual2((int)$a->one('select count(*) as n from diztudo.questoes where concurso_id = ?', [$ev['E17']])['n'], 0, 'rotação: apagado da principal só depois da cópia');
igual2((int)$b->one('select count(*) as n from diztudo.questoes_texto t join diztudo.questoes q on q.id = t.questao_id where q.concurso_id = ?', [$ev['E17']])['n'], 3, 'rotação: textos na auxiliar');
igual2($fam($b, 'E17', 'con'), $famAntes, 'rotação: família preservada');
igual2($b->one("select q.bloco from diztudo.questoes q join diztudo.classificacoes k on k.questao_id = q.id where q.concurso_id = ? and k.disciplina = 'adm'", [$ev['E17']])['bloco'], 'especificos', 'rotação: bloco preservado');
igual2($central->one("select base as questoes_base from diztudo.fila_questoes where arquivo_id = 2")['questoes_base'], 'cebraspe_antigas', 'rotação: central aponta para a auxiliar');
$cand2 = $ir->candidatas('cebraspe', 'con', null, null, 10);
igual2([count($cand2), $cand2[0]['freq'] ?? null], [1, 3], 'depois da rotação, a família continua com 3 concursos');
igual2((int)$a->one('select count(*) as n from diztudo.textos_base')['n'], 1, 'rotação: texto-base usado por 2024 ficou na principal');

// conferência que falha não apaga
$b->execute("create or replace function diztudo.trava() returns trigger language plpgsql as \$\$ begin new.hash := 'adulterado'; return new; end \$\$");
$b->execute('create trigger trava before insert or update on diztudo.questoes for each row execute function diztudo.trava()');
try { (new BasesService($central, $bases27, 2027))->moverConcurso('cebraspe', $ev['E24'], $a, 'cebraspe_antigas', $b); ok(false, 'conferência diferente deveria falhar'); }
catch (\RuntimeException $e) { ok(str_contains($e->getMessage(), 'conferência'), 'rotação: conferência diferente lança erro', $e->getMessage()); }
igual2((int)$a->one('select count(*) as n from diztudo.questoes where concurso_id = ?', [$ev['E24']])['n'], 6, 'rotação: com conferência falha, nada sai da principal');


// órgãos e concursos: cargos do agregador do mesmo órgão e ano viram um concurso só; a família conta concursos
$orgRepo = new \DizTudo\Repository\OrgaosRepository($central);
$evFcc = [];
foreach ([['fcc-2012-tj-pe-analista-judiciario-area-judiciaria', 'FCC - 2012 - TJ-PE - Analista Judiciário - Área Judiciária'],
    ['fcc-2012-tj-pe-tecnico-judiciario-area-administrativa', 'FCC - 2012 - TJ-PE - Técnico Judiciário - Área Administrativa'],
    ['fcc-2013-tj-pe-oficial-de-justica', 'FCC - 2013 - TJ-PE - Oficial de Justiça'], ['portal-77', 'TJ-PE 2012 (portal)'], ['prova-sem-formato', 'qualquer coisa']] as [$cod, $nome]) {
    $evFcc[$cod] = (int)$central->one("insert into diztudo.acervo_eventos (banca, codigo, nome, ano) values ('fcc', ?, ?, ?) returning id", [$cod, $nome, (int)substr(preg_replace('/\D/', '', $nome) ?: '2012', 0, 4)])['id'];
}
$pre = $orgRepo->preencher(1000);
ok($pre['lidos'] >= 5, 'órgãos: eventos lidos', json_encode($pre));
$cc = fn($cod) => $central->one("select concurso_id, orgao_id, orgao_lido_em from diztudo.acervo_eventos where banca = 'fcc' and codigo = ?", [$cod]);
$c1 = $cc('fcc-2012-tj-pe-analista-judiciario-area-judiciaria'); $c2 = $cc('fcc-2012-tj-pe-tecnico-judiciario-area-administrativa'); $c3 = $cc('fcc-2013-tj-pe-oficial-de-justica');
ok($c1['concurso_id'] !== null && $c1['concurso_id'] === $c2['concurso_id'], 'dois cargos do TJ-PE 2012 no mesmo concurso');
ok($c3['concurso_id'] !== $c1['concurso_id'] && $c3['orgao_id'] === $c1['orgao_id'], 'TJ-PE 2013: outro concurso, mesmo órgão');
ok($cc('portal-77')['concurso_id'] !== $c1['concurso_id'], 'evento do portal oficial é o próprio concurso');
ok($cc('prova-sem-formato')['concurso_id'] !== null && $cc('prova-sem-formato')['orgao_id'] === null && $cc('prova-sem-formato')['orgao_lido_em'] !== null, 'sem órgão reconhecido: concurso próprio, marcado como lido');
igual2((int)$central->one("select count(*) as n from diztudo.cargos where nome = 'Analista Judiciário - Área Judiciária' and origem = 'catalogo'")['n'], 1, 'cargo do catálogo gravado');
igual2($orgRepo->preencher(1000)['lidos'], 0, 'segunda rodada: nada a ler');
$central->execute("insert into diztudo.familias (id, banca, disciplina, assunto, concursos, rep_base, rep_id, rep_ano) values (900001, 'fcc', 'por', null, 2, 'x', 1, 2012)");
foreach (['fcc-2012-tj-pe-analista-judiciario-area-judiciaria', 'fcc-2012-tj-pe-tecnico-judiciario-area-administrativa'] as $cod) {
    $l = $cc($cod);
    $central->execute('insert into diztudo.familia_concursos (familia, evento_id, ano, concurso_id) values (900001, ?, 2012, ?)', [$evFcc[$cod], $l['concurso_id']]);
}
$candF = $ir->candidatas('fcc', 'por', null, null, 10);
igual2($candF[0]['freq'] ?? null, 1, 'família: a mesma questão em dois cargos do mesmo concurso conta um concurso');
$ondeF = $ir->familias()->concursos(['900001']);
igual2(count($ondeF['900001'] ?? []), 1, 'onde mais caiu: um por concurso, com o nome do concurso');

// apelidos: a sigla e o nome por extenso do mesmo órgão, em bancas e rodadas diferentes, viram um órgão só
foreach ([['vunesp', 'vunesp-2015-tj-pe-escrevente', 'VUNESP - 2015 - TJ-PE - Escrevente'],
    ['ibfc', 'ibfc-2017-tribunal-de-justica-do-estado-de-pernambuco-tecnico', 'IBFC - 2017 - Tribunal de Justiça do Estado de Pernambuco - Técnico']] as [$bc, $cod, $nome]) {
    $central->execute("insert into diztudo.acervo_eventos (banca, codigo, nome, ano) values (?, ?, ?, ?)", [$bc, $cod, $nome, (int)substr(preg_replace('/\D/', '', $nome), 0, 4)]);
}
$orgRepo->preencher(1000);
$orgDe = fn($bc, $cod) => $central->one('select orgao_id from diztudo.acervo_eventos where banca = ? and codigo = ?', [$bc, $cod])['orgao_id'];
ok($orgDe('ibfc', 'ibfc-2017-tribunal-de-justica-do-estado-de-pernambuco-tecnico') === $c1['orgao_id'] && $orgDe('vunesp', 'vunesp-2015-tj-pe-escrevente') === $c1['orgao_id'],
    'TJ-PE e "Tribunal de Justiça do Estado de Pernambuco": o mesmo órgão, em bancas diferentes');
// apelido manual juntando dois órgãos já gravados: concursos do mesmo ano viram um só
$central->execute("insert into diztudo.acervo_eventos (banca, codigo, nome, ano) values ('fcc', 'fcc-2012-tjpe-sede-assistente', 'FCC - 2012 - Poder Judiciário de Pernambuco - Assistente', 2012)");
$orgRepo->preencher(1000);
$poder = $cc('fcc-2012-tjpe-sede-assistente');
ok($poder['orgao_id'] !== $c1['orgao_id'] && $poder['concurso_id'] !== $c1['concurso_id'], 'nome sem apelido em comum: outro órgão (até cadastrar o apelido)');
$orgRepo->apelidar((int)$c1['orgao_id'], 'Poder Judiciário de Pernambuco');
$poder2 = $cc('fcc-2012-tjpe-sede-assistente');
ok($poder2['orgao_id'] === $c1['orgao_id'] && $poder2['concurso_id'] === $cc('fcc-2012-tj-pe-analista-judiciario-area-judiciaria')['concurso_id'],
    'apelido manual: órgãos e concursos de 2012 juntados', json_encode([$poder2, $c1]));
igual2((int)$central->one('select count(*) as n from diztudo.orgaos where id = ?', [(int)$poder['orgao_id']])['n'], 0, 'órgão duplicado removido');

foreach (['036_taxonomia_preparacao.sql','037_taxonomia_canonico.sql','038_taxonomia_carga.sql'] as $m) $aplicar($central,$m);
$central->execute("insert into diztudo.tax_prep_disciplinas(codigo,nome,area,situacao)
    values ('por','Língua Portuguesa','Linguagens','homologada'),('lin','Linguística','Linguagens','homologada')");
$central->execute("insert into diztudo.tax_prep_catalogo(disciplina,codigo,nome,pai,nivel,elegivel,papel,canonico,situacao)
    values ('por','p09','Crase',null,1,false,'Pai',null,'homologado'),
    ('por','p09s1','Regência','p09',2,true,'Folha',null,'homologado'),
    ('lin','l01','Regência',null,2,true,'Alias','por:p09s1','homologado')");
$central->execute("insert into diztudo.tax_prep_pares(rotulo,texto,origem,chaves,situacao,homologado_em)
    select distinct c.nome_original,t.texto,'novo',array['lin:l01','por:p09s1','lin:lin'],'confirmado',now()
    from diztudo.edital_topicos t join diztudo.edital_conteudos c on c.id=t.conteudo_id");
$sim = json_decode($central->one('select diztudo.tax_carregar(true) as r')['r'], true);
ok($sim['ligacoes'] === 2 * $sim['topicos'] && $sim['topicos'] > 0,'simulação deduplica alias e mantém chave de disciplina');
igual2($central->one('select count(*) n from diztudo.edital_topico_assuntos')['n'],'0','simulação preserva os tópicos');
$central->one('select diztudo.tax_carregar(false)');
$central->one('select diztudo.tax_carregar(false)');
igual2((int)$central->one('select count(*) n from diztudo.edital_topico_assuntos')['n'],$sim['ligacoes'],'repetição sem duplicar vínculos');
igual2($central->one("select count(*) n from diztudo.edital_topicos where assunto is distinct from 'p09s1'")['n'],'0','primeira chave do par é traduzida');

$er->gravar('90',$estr);
igual2($central->one("select count(*) n from diztudo.edital_topicos where texto='Crase' and assunto='p09s1'")['n'],'1','edital reextraído reconhece primeiro o par publicado');

// Um tópico conta em cada vínculo ativo, inclusive quando só indica a disciplina.
$aplicar($central, '039_resumos_taxonomia.sql');
$porFolha = $rs->editais('cebraspe', 'por');
$porDisciplina = $rs->editais('cebraspe', 'lin');
igual2(array_column($porFolha['linhas'], 'topicos', 'assunto'), ['p09s1'=>$sim['topicos']],
    'resumo reconhece a folha canônica mesmo se o rótulo do edital indicar outra disciplina');
igual2(array_column($porDisciplina['linhas'], 'topicos', 'assunto'), [''=>$sim['topicos']],
    'resumo mantém os vínculos de disciplina sem assunto');
$lin = array_values(array_filter($rs->editais('cebraspe', null)['linhas'], fn($l) => $l['disciplina'] === 'lin'));
ok($lin && !array_filter($lin, fn($l) => $l['questoesMedia'] !== null),
    'resumo não atribui a uma disciplina secundária a quantidade de questões declarada para outra');
$central->execute("update diztudo.edital_topico_assuntos set ativo=false where disciplina='lin'");
$qr->atualizarResumos();
igual2($rs->editais('cebraspe', 'lin')['linhas'], [], 'atualização dos resumos exclui vínculos inativos');

$central->execute("insert into diztudo.fila_texto(arquivo_id,situacao) values (3,'extraido'),(4,'extraido')
    on conflict (arquivo_id) do update set situacao=excluded.situacao");
$central->execute("insert into diztudo.fila_questoes(arquivo_id,situacao) values (3,'separado'),(4,'separado')
    on conflict (arquivo_id) do update set situacao=excluded.situacao");
igual2(array_map('strval', array_column($qr->cadernos(1, '3'), 'id')), ['3'],
    'seleção por arquivo encontra somente o caderno pedido mesmo quando há outro mais recente');
igual2($qr->cadernos(1, '123456789'), [], 'arquivo ausente não aciona outro caderno da fila');

$aplicar($central, '040_classificacoes_prontas.sql');
// classificações prontas (migração 040): devolvidas por hash; hash inválido é ignorado
$central->execute("insert into diztudo.classificacoes_prontas (hash, disciplina, assunto, fonte, arquivo_id, n) values
    ('00112233aabbccdd', 'por', 'p01', 'claude:teste', 3, 1), ('00112233aabbccde', 'con', null, 'claude:teste', 3, 2)");
igual2($qr->prontas(['00112233aabbccdd', '00112233aabbccde', 'nao-e-hash', 'ffffffffffffffff']), [
    '00112233aabbccdd' => ['disciplina' => 'por', 'assunto' => 'p01', 'fonte' => 'claude:teste'],
    '00112233aabbccde' => ['disciplina' => 'con', 'assunto' => null, 'fonte' => 'claude:teste']], 'classificações prontas por hash');

$aplicar($central, '041_uso_ia_tokens.sql');
$qr->contarTokens(1000, 50); $qr->contarTokens(500, 25);
igual2(array_map('intval', $central->one('select tokens_entrada as e, tokens_saida as s from diztudo.acervo_uso_ia where dia = current_date')), ['e' => 1500, 's' => 75], 'tokens da classificação somados por dia');

// limite da IA: repete com a espera pedida (por minuto/sobrecarga) e não repete a cota diária
$iaLimite = new class implements \DizTudo\Infra\Ia\Modelo {
    public int $n = 0; public bool $diaria = false;
    public function enviar(string $prompt): array {
        if (++$this->n < 3) throw new \DizTudo\Infra\Ia\ErroIa('limite', true, 1, $this->diaria);
        return ['texto' => 'ok', 'entrada' => 1, 'saida' => 1];
    }
};
$esperas = [];
$svcLim = new \DizTudo\Application\ClassificacaoService($qr, new \DizTudo\Repository\AcervoRepository($central), $iaLimite, 400, null, null, null,
    function (int $s) use (&$esperas) { $esperas[] = $s; });
$enviarLim = new \ReflectionMethod($svcLim, 'enviar');
$rLim = ['pedidos' => 0];
$argsLim = ['pedido', &$rLim, fn() => null, time(), 400];
$respLim = $enviarLim->invokeArgs($svcLim, $argsLim);
igual2([$respLim['texto'], $iaLimite->n, $rLim['pedidos'], $esperas], ['ok', 3, 3, [1, 1]], 'limite por minuto: espera e tenta de novo até 3 vezes');
$iaLimite->n = 0; $iaLimite->diaria = true; $esperas = []; $rLim = ['pedidos' => 0];
$argsLim = ['pedido', &$rLim, fn() => null, time(), 400];
try { $enviarLim->invokeArgs($svcLim, $argsLim); ok(false, 'cota diária deveria lançar'); }
catch (\DizTudo\Infra\Ia\ErroIa $e) { igual2([$iaLimite->n, $rLim['pedidos'], $esperas], [1, 1, []], 'cota diária: não repete'); }

// carga sem IA (migração 042): bases pausadas recebem a carga só no processo dela; questões sem classificação ficam sem
// família; a classificação depois preenche as colunas sem trocar os ids
$aplicar($central, '042_carga_questoes.sql');
$aplicar($central, '043_partes_de_pacote.sql');
$central->execute("update diztudo.questoes_bases set situacao = 'somente_leitura' where id in ('cebraspe', 'cebraspe_antigas')");
$central->execute("update diztudo.fila_questoes set situacao = 'classificado' where situacao = 'separado'");
$textoCarga = '';
for ($i = 1; $i <= 12; $i++) $textoCarga .= "$i A afirmação de carga número $i trata de um assunto jurídico qualquer, com texto suficiente.\n\n";
$central->execute("insert into diztudo.acervo_arquivos (id, banca, evento, tipo, categoria, status, descricao, nome_arquivo, texto)
    values (500, 'cebraspe', 'E24', 'prova_objetiva', 'prova', 'extraido', 'Caderno de carga', 'carga.pdf', ?)", [$textoCarga]);
$central->execute("insert into diztudo.fila_texto (arquivo_id, situacao) values (500, 'extraido') on conflict (arquivo_id) do update set situacao = 'extraido'");
$central->execute("insert into diztudo.fila_questoes (arquivo_id, situacao) values (500, 'separado')");
$fmtCarga = null;
$hash1 = \DizTudo\Domain\RegrasQuestoes::hash(\DizTudo\Domain\RegrasQuestoes::separar('cebraspe', $textoCarga, $fmtCarga)[0]['texto']);
$central->execute("insert into diztudo.classificacoes_prontas (hash, disciplina, assunto, fonte, arquivo_id, n) values (?, 'por', 'p01', 'claude:teste', 500, 1)", [$hash1]);
$acervoCarga = new \DizTudo\Repository\AcervoRepository($central);
$basesPausadas = new BasesQuestoes($registro, fn(string $id) => $conexoes[$id] ?? null, 2026);   // processo novo lê o registro pausado
igual2(array_column((new QuestoesRepository($central, $basesPausadas))->paraCarregar(10), 'id'), [], 'carga: bases pausadas ficam de fora sem a liberação');
$basesCarga = $basesPausadas->liberadaParaCarga();
igual2([$basesPausadas->paraGravar('cebraspe', 2024), $basesCarga->paraGravar('cebraspe', 2024)[0] ?? null], [null, 'cebraspe'], 'carga: liberação só na cópia, o registro segue pausado');
$qrCarga = new QuestoesRepository($central, $basesCarga);
$svcCarga = new \DizTudo\Application\ClassificacaoService($qrCarga, $acervoCarga, null, 0, new ItensRepository($central, $basesCarga), $basesCarga);
$rCarga = $svcCarga->carregar(fn($m) => print("  $m\n"), 60, 10);
igual2([$rCarga['cadernos'], $rCarga['questoes'], $rCarga['classificadas'], $rCarga['completos']], [1, 12, 1, 0], 'carga: 12 questões, 1 já classificada pela pronta');
igual2($central->one("select situacao from diztudo.fila_questoes where arquivo_id = 500")['situacao'], 'carregado', 'carga: caderno fica carregado');
igual2(array_map('intval', $a->one("select count(*) as q, count(k.disciplina) as d, (select count(*) from diztudo.questoes_texto t join diztudo.questoes q2 on q2.id = t.questao_id where q2.arquivo_id = 500) as t,
    (select count(t.familia) from diztudo.questoes_texto t join diztudo.questoes q2 on q2.id = t.questao_id where q2.arquivo_id = 500) as f
    from diztudo.questoes q left join diztudo.classificacoes k on k.questao_id = q.id where q.arquivo_id = 500")), ['q' => 12, 'd' => 1, 't' => 12, 'f' => 1], 'carga: texto de todas, família só da classificada');
igual2($svcCarga->carregar(fn() => null, 60, 10)['motivo'], 'fila vazia', 'carga: não repete o caderno');
$hash2 = \DizTudo\Domain\RegrasQuestoes::hash(\DizTudo\Domain\RegrasQuestoes::separar('cebraspe', $textoCarga, $fmtCarga)[1]['texto']);
$central->execute("insert into diztudo.classificacoes_prontas (hash, disciplina, assunto, fonte, arquivo_id, n, criado_em) values (?, 'por', 'p03', 'claude:agendado', 500, 2, now())", [$hash2]);
$rPr = $svcCarga->aplicarProntas(fn($m) => print("  $m\n"), 60);
igual2([$rPr['cadernos'], $rPr['completos'], $central->one("select situacao from diztudo.fila_questoes where arquivo_id = 500")['situacao']], [1, 0, 'carregado'],
    'prontas novas: aplicadas sem IA, caderno segue carregado');
igual2(array_map('intval', $a->one("select count(k.disciplina) as d, count(*) filter (where q.numero = 2 and k.assunto = 'p03') as nova from diztudo.questoes q left join diztudo.classificacoes k on k.questao_id = q.id where q.arquivo_id = 500")),
    ['d' => 2, 'nova' => 1], 'prontas novas: questão 2 classificada na base');
igual2($svcCarga->aplicarProntas(fn() => null, 60)['cadernos'], 0, 'prontas novas: não reaplica');
// pronta gravada a partir de outro caderno do mesmo concurso (questão comum entre cargos) também chega ao 500
$central->execute("insert into diztudo.acervo_arquivos (id, banca, evento, tipo, categoria, status, descricao, nome_arquivo)
    values (501, 'cebraspe', 'E24', 'prova_objetiva', 'prova', 'extraido', 'Outro cargo', 'outro.pdf')");
$hash3 = \DizTudo\Domain\RegrasQuestoes::hash(\DizTudo\Domain\RegrasQuestoes::separar('cebraspe', $textoCarga, $fmtCarga)[2]['texto']);
$central->execute("insert into diztudo.classificacoes_prontas (hash, disciplina, assunto, fonte, arquivo_id, n, criado_em) values (?, 'por', 'p03', 'claude:haiku', 501, 7, now())", [$hash3]);
igual2($svcCarga->aplicarProntas(fn($m) => print("  $m\n"), 60)['cadernos'], 1, 'prontas de outro caderno do concurso: aplicadas');
igual2((int)$a->one("select count(k.disciplina) as d from diztudo.questoes q join diztudo.classificacoes k on k.questao_id = q.id where q.arquivo_id = 500")['d'], 3, 'prontas de outro caderno: questão 3 classificada');
igual2($svcCarga->aplicarProntas(fn() => null, 60)['cadernos'], 0, 'prontas de outro caderno: não reaplica');
$idsAntes = array_column($a->query('select id from diztudo.questoes where arquivo_id = 500 order by numero'), 'id');
$iaCarga = new class implements \DizTudo\Infra\Ia\Modelo {
    public int $pedidos = 0;
    public function enviar(string $prompt): array {
        $this->pedidos++;
        preg_match_all('/^\s*(\d+)\s*[\.\):\-]/m', $prompt, $m);
        $itens = array_map(fn($n) => ['n' => $n, 'd' => 'por', 'a' => 'p02'], range(1, 12));
        return ['texto' => json_encode($itens), 'entrada' => 1, 'saida' => 1];
    }
};
$svcCls = new \DizTudo\Application\ClassificacaoService($qrCarga, $acervoCarga, $iaCarga, 400, new ItensRepository($central, $basesCarga), $basesCarga, 'teste:modelo');
$rCls = $svcCls->processar(fn($m) => print("  $m\n"), 60, 5, '500');
igual2([$rCls['cadernos'], $iaCarga->pedidos > 0], [1, true], 'classificação de caderno carregado: usa a IA só nas que faltam');
igual2(array_column($a->query('select id from diztudo.questoes where arquivo_id = 500 order by numero'), 'id'), $idsAntes, 'classificação de caderno carregado: ids das questões mantidos');
igual2(array_map('intval', $a->one("select count(k.disciplina) as d, count(*) filter (where q.numero = 1 and k.assunto = 'p01') as pronta,
    (select count(t.familia) from diztudo.questoes_texto t join diztudo.questoes q2 on q2.id = t.questao_id where q2.arquivo_id = 500) as f
    from diztudo.questoes q left join diztudo.classificacoes k on k.questao_id = q.id where q.arquivo_id = 500")), ['d' => 12, 'pronta' => 1, 'f' => 12], 'classificação de caderno carregado: todas classificadas, pronta preservada, famílias');
igual2([$central->one("select situacao from diztudo.fila_questoes where arquivo_id = 500")['situacao'], $a->one("select modelo_ia from diztudo.cadernos where arquivo_id = 500")['modelo_ia']],
    ['classificado', 'teste:modelo'], 'classificação de caderno carregado: classificado e com o modelo');

igual2(array_column($a->query("select q.numero, k.fonte from diztudo.classificacoes k join diztudo.questoes q on q.id = k.questao_id where q.arquivo_id = 500 and q.numero in (1, 2, 3) order by q.numero"), 'fonte'),
    ['claude:teste', 'claude:agendado', 'claude:haiku'], 'classificação em tabela própria, com a fonte de cada questão (pronta, agendada, pronta de outro caderno)');
try { $a->execute("insert into diztudo.classificacoes (questao_id, disciplina, fonte) select id, 'Português!', 'x' from diztudo.questoes where arquivo_id = 500 and numero = 4 on conflict do nothing"); ok(false, 'código de disciplina fora do formato'); }
catch (\Throwable) { ok(true, 'código de disciplina fora do formato'); }

try { $a->execute("update diztudo.questoes set concurso_id = concurso_id + 1 where arquivo_id = 500 and numero = 1"); ok(false, 'questão com concurso diferente do caderno'); }
catch (\Throwable) { ok(true, 'questão com concurso diferente do caderno'); }

// pacote ZIP (migração 043): cada PDF vira um arquivo do acervo com o texto tirado do pacote; repetir não duplica
$central->execute("create sequence if not exists diztudo.teste_arquivos_seq start 100000");
$central->execute("alter table diztudo.acervo_arquivos alter column id set default nextval('diztudo.teste_arquivos_seq')");
$central->execute("create unique index if not exists teste_arquivos_nome on diztudo.acervo_arquivos (banca, evento, nome_arquivo)");
$central->execute("insert into diztudo.acervo_arquivos (id, banca, evento, tipo, categoria, status, descricao, nome_arquivo, url, texto)
    values (600, 'cebraspe', 'E24', 'prova_objetiva', 'prova', 'extraido', 'Provas aplicadas (tipo A)', 'pacote.zip', 'https://x/pacote.zip', ?)",
    ["=== prova_cargo1.pdf ===\n" . $textoCarga . "\n=== Gabarito definitivo.pdf ===\n1 C 2 E\n"]);
$partesPac = \DizTudo\Domain\RegrasPacotes::desmembrar((string)$acervoCarga->texto('600'));
igual2([$acervoCarga->criarPartes(['id' => '600', 'descricao' => 'Provas aplicadas (tipo A)'], $partesPac), $acervoCarga->criarPartes(['id' => '600', 'descricao' => 'x'], $partesPac)], [2, 0],
    'pacote: uma parte por PDF, sem duplicar');
$filhos = $central->query("select id, tipo, descricao, pdf_status from diztudo.acervo_arquivos where pacote_id = 600 order by pacote_ordem");
igual2(array_map(fn($f) => [$f['tipo'], $f['pdf_status']], $filhos), [['prova_objetiva', 'pacote'], ['gabarito_definitivo', 'pacote']], 'pacote: prova e gabarito pelo nome, fora das filas de PDF');
igual2(trim((string)(new \DizTudo\Repository\AcervoRepository($central))->texto((string)$filhos[0]['id'])), trim($textoCarga), 'pacote: texto da parte vem do pacote');
igual2(in_array((string)$filhos[0]['id'], array_map(fn($l) => (string)$l['id'], (new \DizTudo\Repository\SeparacaoRepository($central))->pendentes(50)), true), true, 'pacote: a parte entra na fila da separação');

// expurgo e recarga (migração 045): concurso com caderno sem texto fica como está; concurso com texto é separado de novo,
// a classificação vira pronta com o hash novo, o caderno sai da base e volta à fila; a carga grava de novo, classificado
$aplicar($central, '044_pdf_status_pacote.sql');
$aplicar($central, '045_expurgo_questoes_e_recarga.sql');
$expQ = new \DizTudo\Repository\ExpurgoQuestoesRepository($central);
$recarga = new \DizTudo\Application\RecargaService($central, $acervoCarga, $basesCarga, $expQ);
$central->execute("insert into diztudo.recarga_questoes (arquivo_id, base, concurso_id, motivo) values (500, 'cebraspe', ?, 'teste') on conflict (arquivo_id) do update set situacao = 'pendente'", [$ev['E24']]);
$rRec = $recarga->processar(fn($m) => print("  $m\n"), 60, ['cebraspe']);
igual2([$rRec['falhas'] >= 1, $central->one("select situacao from diztudo.recarga_questoes where arquivo_id = 500")['situacao'],
    (int)$a->one("select count(*) as n from diztudo.questoes where arquivo_id = 500")['n'],
    (int)$central->one("select count(*) as n from diztudo.questoes_expurgo where etapa = 'recarga' and motivo = 'texto_indisponivel'")['n'] > 0],
    [true, 'falhou', 12, true], 'recarga: concurso com caderno sem texto fica como está e vai para o expurgo');

$central->execute("insert into diztudo.acervo_eventos (banca, codigo, nome, ano) values ('cebraspe', 'E23', 'TCU 2023', 2023)");
$e23 = (int)$central->one("select id from diztudo.acervo_eventos where codigo = 'E23'")['id'];
$central->execute("insert into diztudo.concursos (id, banca, ano, nome, chave) values (?, 'cebraspe', 2023, 'TCU 2023', ?)", [$e23, 'e:' . $e23]);
$central->execute('update diztudo.acervo_eventos set concurso_id = ? where id = ?', [$e23, $e23]);
$colado = "Acerca do tema, julgue os itens a seguir.\n\n";
for ($i = 1; $i <= 12; $i++) $colado .= "$i O item número $i da recarga trata de um assunto jurídico qualquer, com texto suficiente." . ($i === 6 ? "\nNo que se refere a outro tema, julgue os itens seguintes." : '') . "\n\n";
$central->execute("insert into diztudo.acervo_arquivos (id, banca, evento, tipo, categoria, status, descricao, nome_arquivo, texto)
    values (700, 'cebraspe', 'E23', 'prova_objetiva', 'prova', 'extraido', 'Caderno recarga', 'recarga.pdf', ?)", [$colado]);
$central->execute("insert into diztudo.fila_texto (arquivo_id, situacao) values (700, 'extraido') on conflict (arquivo_id) do update set situacao = 'extraido'");
$central->execute("insert into diztudo.fila_questoes (arquivo_id, situacao) values (700, 'separado')");
// carga antiga simulada: o item 6 fica com outro hash (como o do texto com o comando colado) e tudo classificado
$svcCarga->carregar(fn() => null, 60, 10);
igual2($central->one("select situacao from diztudo.fila_questoes where arquivo_id = 700")['situacao'], 'carregado', 'recarga: caderno de teste carregado');
$a->execute("update diztudo.questoes set hash = 'antigo6' where arquivo_id = 700 and numero = 6");
$a->execute("insert into diztudo.classificacoes (questao_id, disciplina, assunto, fonte) select id, 'adm', null, 'teste:antiga' from diztudo.questoes where arquivo_id = 700
    on conflict (questao_id) do update set disciplina = 'adm', fonte = 'teste:antiga'");
$central->execute("insert into diztudo.recarga_questoes (arquivo_id, base, concurso_id, motivo) values (700, 'cebraspe', ?, 'teste') on conflict (arquivo_id) do update set situacao = 'pendente'", [$e23]);
$rRec2 = $recarga->processar(fn($m) => print("  $m\n"), 60, ['cebraspe']);
igual2([$rRec2['cadernos'], $rRec2['prontas'], $rRec2['ausentes'], $central->one("select situacao from diztudo.recarga_questoes where arquivo_id = 700")['situacao'],
    $central->one("select situacao from diztudo.fila_questoes where arquivo_id = 700")['situacao'], (int)$a->one("select count(*) as n from diztudo.cadernos where arquivo_id = 700")['n']],
    [1, 12, 0, 'feito', 'separado', 0], 'recarga: classificações guardadas, caderno fora da base e de volta à fila');
$exp6 = $central->one("select situacao, detalhe->>'hash_antigo' as antigo from diztudo.questoes_expurgo where etapa = 'recarga' and motivo = 'texto_corrigido' and arquivo_id = 700 and numero = 6");
igual2([$exp6['situacao'] ?? null, $exp6['antigo'] ?? null], ['tratado', 'antigo6'], 'recarga: item com hash novo registrado no expurgo como tratado');
$svcCarga->carregar(fn() => null, 60, 10);
igual2([$central->one("select situacao from diztudo.fila_questoes where arquivo_id = 700")['situacao'],
    (int)$a->one("select count(*) as n from diztudo.questoes q join diztudo.classificacoes k on k.questao_id = q.id where q.arquivo_id = 700 and k.fonte = 'teste:antiga'")['n']],
    ['classificado', 12], 'recarga: a carga grava de novo, já classificado pelas prontas');
igual2($recarga->processar(fn() => null, 60, ['cebraspe'])['concursos'], 0, 'recarga: nada mais pendente');

// expurgo: registrar de novo o mesmo caso só atualiza o detalhe e mantém a situação
$expQ->registrar([['etapa' => 'quarentena', 'motivo' => 'alternativa_perdida', 'banca' => 'cebraspe', 'arquivo_id' => 700, 'numero' => 3, 'detalhe' => ['v' => 1]]]);
$central->execute("update diztudo.questoes_expurgo set situacao = 'descartado' where etapa = 'quarentena' and arquivo_id = 700");
$expQ->registrar([['etapa' => 'quarentena', 'motivo' => 'alternativa_perdida', 'banca' => 'cebraspe', 'arquivo_id' => 700, 'numero' => 3, 'detalhe' => ['v' => 2]]]);
igual2(array_map(fn($l) => [$l['situacao'], $l['v']], $central->query("select situacao, detalhe->>'v' as v from diztudo.questoes_expurgo where etapa = 'quarentena' and arquivo_id = 700")),
    [['descartado', '2']], 'expurgo: sem duplicar, detalhe atualizado, situação mantida');
$central->execute("insert into diztudo.fila_questoes (arquivo_id, situacao) values (700, 'carregado') on conflict (arquivo_id) do nothing");
$central->execute("update diztudo.fila_questoes set situacao = 'revisar', problemas = '{numeracao_duplicada:2}' where arquivo_id = 700");
$expQ->atualizarSeparacao();
$sep = $central->one("select situacao, detalhe->'problemas'->>0 as p from diztudo.questoes_expurgo where etapa = 'separacao' and arquivo_id = 700");
$central->execute("update diztudo.fila_questoes set situacao = 'separado' where arquivo_id = 700");
$expQ->atualizarSeparacao();
igual2([$sep['situacao'] ?? null, $sep['p'] ?? null, $central->one("select situacao from diztudo.questoes_expurgo where etapa = 'separacao' and arquivo_id = 700")['situacao']],
    ['pendente', 'numeracao_duplicada:2', 'tratado'], 'expurgo: caderno em revisar entra e sai como tratado quando separa');

// triagem do expurgo da separação: documento que não é prova objetiva entra descartado e assim fica
$central->execute("insert into diztudo.acervo_arquivos (id, banca, evento, tipo, categoria, status, descricao, nome_arquivo) values (702, 'cebraspe', 'E23', 'prova_objetiva', 'prova', 'extraido', 'PROVA ORAL - MALOTE 3', 'oral.pdf')");
$central->execute("insert into diztudo.fila_questoes (arquivo_id, situacao, problemas) values (702, 'sem_questoes', '{poucas_questoes:3}')");
$expQ->atualizarSeparacao();
$expQ->atualizarSeparacao();
$tri = $central->one("select situacao, detalhe->>'triagem' as t from diztudo.questoes_expurgo where etapa = 'separacao' and arquivo_id = 702");
igual2([$tri['situacao'] ?? null, $tri['t'] ?? null], ['descartado', 'nao_e_prova_objetiva'], 'expurgo: prova oral entra descartada e continua descartada');

// estruturas de edital prontas (migração 048): aplicadas sem IA, com a ligação tópico → assunto dada na pronta
$aplicar($central, '048_estruturas_prontas.sql');
$central->execute("insert into diztudo.acervo_arquivos (id, banca, evento, tipo, categoria, status, descricao, nome_arquivo) values (800, 'cebraspe', 'E23', 'edital_abertura', 'edital', 'extraido', 'Edital de abertura', 'edital.pdf')");
$central->execute("insert into diztudo.edital_estruturas_prontas (arquivo_id, estrutura, fonte) values (800, ?::jsonb, 'claude:haiku-5.5')", [json_encode([
    'dataProva' => '2026-03-01', 'comuns' => [['nome' => 'Língua Portuguesa', 'disciplina' => 'por', 'bloco' => 'basicos', 'questoes' => 10,
        'topicos' => [['texto' => 'Emprego do sinal indicativo de crase', 'assuntos' => [['disciplina' => 'por', 'assunto' => 'p09s1'], ['disciplina' => 'por', 'assunto' => 'naoexiste']]], 'Ortografia oficial']]],
    'cargos' => [['cargo' => 'Analista – Área: Teste', 'disciplinas' => [['nome' => 'Conhecimentos de teste', 'disciplina' => 'adm', 'bloco' => 'especificos', 'topicos' => ['Ato administrativo']]]]]], JSON_UNESCAPED_UNICODE)]);
$svcP = new \DizTudo\Application\EstruturaEditaisService($er, new \DizTudo\Repository\AcervoRepository($central), null, (new \DizTudo\Repository\TaxonomiaRepository($central))->paraReconhecer(), 60);
$rp = $svcP->processar(fn($m) => print("  $m\n"), 60);
$lig = $central->query("select t.texto, l.disciplina, l.assunto from diztudo.edital_topico_assuntos l join diztudo.edital_topicos t on t.id = l.topico_id
    join diztudo.edital_conteudos c on c.id = t.conteudo_id join diztudo.edital_blocos b on b.id = c.bloco_id join diztudo.edital_cargos g on g.id = b.cargo_id where g.arquivo_id = 800");
$lig = array_values(array_filter($lig, fn($l) => $l['disciplina'] === 'por'));   // pares publicados da taxonomia também podem ligar
igual2([$rp['prontas'], $rp['cargos'], $lig, (bool)$central->one("select aplicada_em is not null as ok from diztudo.edital_estruturas_prontas where arquivo_id = 800")['ok'],
    $central->one("select c.disciplina from diztudo.edital_conteudos c join diztudo.edital_blocos b on b.id = c.bloco_id join diztudo.edital_cargos g on g.id = b.cargo_id where g.arquivo_id = 800 and c.nome_original = 'Conhecimentos de teste'")['disciplina']],
    [1, 1, [['texto' => 'Emprego do sinal indicativo de crase', 'disciplina' => 'por', 'assunto' => 'p09s1']], true, 'adm'],
    'estrutura pronta: aplicada sem IA, código da disciplina e ligação só com assunto válido');
igual2($svcP->processar(fn() => null, 60)['prontas'], 0, 'estrutura pronta: não reaplica');
// alias de assunto (migração 038): o assunto reconhecido pelo nome pode ser um alias, que não existe em diztudo.assuntos – grava o canônico;
// e uma pronta interrompida no meio (edital já com cargos) é retomada
$central->execute("insert into diztudo.assunto_alias (alias_disciplina, alias_codigo, pai, nome, canonico_disciplina, canonico_codigo) values ('adm', 'zalias1', null, 'Zebras alienígenas quânticas', 'por', 'p09s1') on conflict do nothing");
$central->execute("insert into diztudo.acervo_arquivos (id, banca, evento, tipo, categoria, status, descricao, nome_arquivo) values (811, 'cebraspe', 'E23', 'edital_abertura', 'edital', 'extraido', 'Edital de abertura', 'edital_alias.pdf')");
$central->execute("insert into diztudo.edital_cargos (arquivo_id, cargo, cargo_chave) values (811, 'Analista Alias', ?)", [\DizTudo\Domain\RegrasEdital::chaveCargo('Analista Alias')]);
$central->execute("insert into diztudo.edital_estruturas_prontas (arquivo_id, estrutura, fonte) values (811, ?::jsonb, 'claude:regras')", [json_encode([
    'dataProva' => '', 'comuns' => [], 'cargos' => [['cargo' => 'Analista Alias', 'disciplinas' => [['nome' => 'Direito Administrativo', 'bloco' => 'especificos',
        'topicos' => ['Zebras alienígenas quânticas', 'Tópico sem assunto nenhum xyzw']]]]]], JSON_UNESCAPED_UNICODE)]);
\DizTudo\Domain\RegrasQuestoes::usarTaxonomia(fn() => (new \DizTudo\Repository\TaxonomiaRepository($central))->carregar());
$rAl = $svcP->processar(fn($m) => print("  $m\n"), 60);
igual2([$rAl['prontas'], $central->query("select t.disciplina, t.assunto from diztudo.edital_topicos t join diztudo.edital_conteudos c on c.id = t.conteudo_id
    join diztudo.edital_blocos b on b.id = c.bloco_id join diztudo.edital_cargos g on g.id = b.cargo_id where g.arquivo_id = 811 order by t.ordem")],
    [1, [['disciplina' => 'por', 'assunto' => 'p09s1'], ['disciplina' => null, 'assunto' => null]]],
    'estrutura pronta: assunto alias vira o canônico e a pronta de edital já com cargos é retomada');

// lotes de estruturas no armazenamento (migração 050): SHA-256 conferido, cada estrutura vira pronta e é aplicada
$aplicar($central, '050_estruturas_lotes.sql');
$central->execute("insert into diztudo.acervo_arquivos (id, banca, evento, tipo, categoria, status, descricao, nome_arquivo) values (801, 'cebraspe', 'E23', 'edital_abertura', 'edital', 'extraido', 'Edital 2', 'edital2.pdf')");
$loteGz = gzencode(json_encode(['801' => ['cargos' => [['cargo' => 'Técnico', 'disciplinas' => [['nome' => 'Língua Portuguesa', 'disciplina' => 'por', 'bloco' => 'basicos', 'topicos' => ['Ortografia oficial']]]]]],
    '999999' => ['cargos' => []], 'x' => 1], JSON_UNESCAPED_UNICODE));
$central->execute("insert into diztudo.edital_estruturas_lotes (objeto, banca, deposito, sha256, fonte) values ('_estruturas/bom.json.gz', 'cebraspe', 1, ?, 'claude:regras'), ('_estruturas/ruim.json.gz', 'cebraspe', 1, 'abc', 'claude:regras')", [hash('sha256', $loteGz)]);
$svcL = new \DizTudo\Application\EstruturaEditaisService($er, new \DizTudo\Repository\AcervoRepository($central), null, (new \DizTudo\Repository\TaxonomiaRepository($central))->paraReconhecer(), 60, null,
    fn(string $b, int $d, string $o) => $loteGz);
$rl = $svcL->processar(fn($m) => print("  $m\n"), 60);
igual2([$rl['prontas'], (int)$central->one("select count(*) as n from diztudo.edital_cargos where arquivo_id = 801")['n'],
    (int)$central->one("select editais from diztudo.edital_estruturas_lotes where objeto = '_estruturas/bom.json.gz' and aplicado_em is not null")['editais'],
    (bool)$central->one("select erro is not null as e from diztudo.edital_estruturas_lotes where objeto = '_estruturas/ruim.json.gz'")['e']],
    [1, 1, 1, true], 'lote de estruturas: lido do armazenamento, conferido e aplicado; SHA errado fica com erro');

// logs do servidor no banco (migração 047): fim do arquivo, com conexão mascarada
$aplicar($central, '047_servidor_logs.sql');
$dirLogs = sys_get_temp_dir() . '/diztudo_logs_teste';
@mkdir($dirLogs);
file_put_contents("$dirLogs/acervo_carga_cebraspe.log", "inicio\nconectando postgresql://u:segredo@host/db\nfim\n");
\DizTudo\Infra\ServidorLogs::publicar($central, $dirLogs);
$lg = $central->one("select conteudo from diztudo.servidor_logs where nome = 'acervo_carga_cebraspe.log'");
igual2([str_contains($lg['conteudo'] ?? '', 'fim'), str_contains($lg['conteudo'] ?? '', 'segredo'),
    (bool)$central->one("select 1 as x from diztudo.servidor_logs where nome = '_marcas_e_travas'")], [true, false, true], 'logs do servidor: gravados no banco e mascarados');

echo $falhas ? "\n$falhas de $total testes falharam\n" : "$total testes de integração passaram\n";
exit($falhas ? 1 : 0);
