<?php
declare(strict_types=1);

// Questões distribuídas por base, com Postgres local: um banco central e duas bases da mesma banca (principal com
// janela de 10 anos e auxiliar). Cobre gravação na base certa, resumo de incidência, famílias entre bases, caderno,
// gabarito e a rotação (copiar, conferir, apagar).
//   DIZTUDO_TESTE_PG='postgresql://postgres@127.0.0.1:5433' php tests/bases_integracao.php
// Usa (e recria) os bancos central, base_a e base_b nesse servidor.
require __DIR__ . '/../src/bootstrap.php';

use DizTudo\Application\BasesService;
use DizTudo\Application\CadernoService;
use DizTudo\Infra\Db\BasesQuestoes;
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
$central = new PdoDatabase("$pg/central?sslmode=disable");
$a = new PdoDatabase("$pg/base_a?sslmode=disable");
$b = new PdoDatabase("$pg/base_b?sslmode=disable");

// banco central mínimo (as tabelas que as questões usam) + migração 014
if (!$adm->one("select 1 as x from pg_roles where rolname = 'diztudo_api'")) $adm->execute('create role diztudo_api');
foreach (["create schema diztudo",
    "create table diztudo.acervo_eventos (banca text, codigo text, nome text, ano int, primary key (banca, codigo))",
    "create table diztudo.acervo_arquivos (id bigint primary key, banca text, evento text, tipo text, categoria text, descricao text, status text,
        questoes_status text, questoes smallint, questoes_tentativas smallint not null default 0, gabarito_tentado_em timestamptz)",
    "create table diztudo.acervo_uso_ia (dia date primary key, pedidos int not null default 0)"] as $sql) $central->execute($sql);
$migracao = function (string $arq): array {
    $linhas = array_filter(explode("\n", file_get_contents($arq)), fn($l) => !str_starts_with(ltrim($l), '--'));
    $cmds = array_map('trim', explode(';', implode("\n", $linhas)));
    return array_values(array_filter($cmds, fn($c) => $c !== '' && !preg_match('/^(begin|commit)$/i', $c)));
};
foreach ($migracao(__DIR__ . '/../migrations/014_questoes_bases.sql') as $c) $central->execute($c);
foreach ($migracao(__DIR__ . '/../migrations/015_taxonomia_e_editais.sql') as $c) $central->execute($c);
$central->execute("update diztudo.questoes_bases set situacao = 'cheia' where id not in ('cebraspe', 'cebraspe_antigas')");
foreach ([$a, $b] as $base) {
    foreach ($migracao(__DIR__ . '/../migrations/bancas/001_questoes.sql') as $c) $base->execute($c);
    foreach ($migracao(__DIR__ . '/../migrations/bancas/002_bloco.sql') as $c) $base->execute($c);
}

$conexoes = ['cebraspe' => $a, 'cebraspe_antigas' => $b];
$bases = new BasesQuestoes(fn() => $central->query('select id, bancas, papel, janela_anos, ano_inicio, ano_fim, situacao from diztudo.questoes_bases'),
    fn(string $id) => $conexoes[$id] ?? null, 2026);
$qr = new QuestoesRepository($central, $bases);
$ir = new ItensRepository($central, $bases);

igual2($bases->paraGravar('cebraspe', 2020)[0] ?? null, 'cebraspe', 'roteamento: 2020 na principal (janela de 10 anos)');
igual2($bases->paraGravar('cebraspe', 2016)[0] ?? null, 'cebraspe_antigas', 'roteamento: 2016 na auxiliar');
igual2($bases->paraGravar('fgv', 2024), null, 'roteamento: banca sem base configurada fica de fora');
igual2($bases->bancasConfiguradas(), ['cebraspe'], 'bancas configuradas');

// concursos: 2016 (vai para a auxiliar) e 2017, 2024 (principal)
foreach ([['E16', 2016, 'TRF 2016'], ['E17', 2017, 'STF 2017'], ['E24', 2024, 'STJ 2024']] as [$ev, $ano, $nome]) {
    $central->execute("insert into diztudo.acervo_eventos values ('cebraspe', ?, ?, ?)", [$ev, $nome, $ano]);
}
$enun = ['Acerca dos direitos fundamentais, a liberdade de expressão admite censura prévia em casos excepcionais previstos em lei',
         'O princípio da legalidade administrativa impõe que o administrador só pode agir conforme autorização legal expressa',
         'A crase é obrigatória antes de palavras masculinas quando houver a preposição a seguida de artigo definido'];
$caderno = function (int $id, string $ev, int $ano, array $variacao) use ($central, $qr, $ir, $bases, $enun) {
    $central->execute("insert into diztudo.acervo_arquivos (id, banca, evento, tipo, categoria, descricao, status) values (?, 'cebraspe', ?, 'prova_objetiva', 'prova', 'Caderno', 'extraido')", [$id, $ev]);
    $c = ['id' => $id, 'banca' => 'cebraspe', 'evento' => $ev, 'ano' => $ano, 'descricao' => 'Caderno'];
    [$baseId, $base] = $bases->paraGravar('cebraspe', $ano);
    $qs = [];
    foreach ([['con', 'c01'], ['adm', 'a01'], ['por', 'p01']] as $k => [$d, $as]) $qs[] = ['n' => $k + 1, 'hash' => "h$ev$k", 'disciplina' => $d, 'assunto' => $as,
        'enunciado' => $enun[$k] . $variacao[$k], 'alternativas' => [], 'contexto' => null, 'base' => $k === 2 ? 'Texto-base comum sobre crase' : '', 'gabarito' => 'C',
        'bloco' => $k === 1 ? 'especificos' : 'basicos'];
    $qr->gravar($c, $qs, $baseId, $base);
    $ir->gravar($c, $qs, $base);
    return $baseId;
};
igual2($caderno(1, 'E16', 2016, ['', '', '']), 'cebraspe_antigas', 'caderno de 2016 gravado na auxiliar');
igual2($caderno(2, 'E17', 2017, [' em situações de guerra', ' e regulamentos', '']), 'cebraspe', 'caderno de 2017 gravado na principal');
$caderno(3, 'E24', 2024, [' conforme a Constituição', '', ' femininas e masculinas']);

igual2((int)$a->one('select count(*) as n from diztudo.acervo_itens')['n'], 6, 'principal com 6 itens (2017 e 2024)');
igual2((int)$b->one('select count(*) as n from diztudo.acervo_itens')['n'], 3, 'auxiliar com 3 itens (2016)');
$fam = fn($db, $ev, $d) => $db->one('select familia from diztudo.acervo_itens where evento = ? and disciplina = ?', [$ev, $d])['familia'];
ok($fam($a, 'E17', 'con') === $fam($b, 'E16', 'con'), 'família entre bases: questão de 2017 parecida com a de 2016 na mesma família');
ok($fam($a, 'E24', 'con') === $fam($b, 'E16', 'con'), 'família: 2024 também na mesma família');
ok($fam($a, 'E24', 'con') !== $fam($a, 'E24', 'adm'), 'famílias diferentes para disciplinas diferentes');

$inc = $qr->incidencia('cebraspe', null, null);
igual2([$inc['questoes'], $inc['concursos'], $inc['cadernos'], $inc['anos']], [9, 3, 3, [2016, 2024]], 'incidência pelo resumo do central');
igual2($qr->incidencia('cebraspe', 2020, 'con')['questoes'], 1, 'incidência filtrada por ano e disciplina');
igual2($qr->incidencia('cebraspe', null, null)['blocos'], [['bloco' => 'basicos', 'n' => 6], ['bloco' => 'especificos', 'n' => 3]], 'incidência por bloco');
igual2($qr->incidencia('cebraspe', null, null, 'especificos')['linhas'][0]['disciplina'] ?? null, 'adm', 'incidência filtrada por bloco');
// taxonomia e estrutura do edital no central
$tx = new \DizTudo\Repository\TaxonomiaRepository($central);
[$dTx, $aTx] = $tx->carregar();
ok(count($dTx) === count(\DizTudo\Domain\RegrasQuestoes::DISCIPLINAS) && isset($aTx['por']['p09']) && ($tx->paraReconhecer()['inf']['apelidos'][0] ?? '') === 'informatica', 'taxonomia carregada do banco (todas as disciplinas, assuntos, apelidos)');
$central->execute("insert into diztudo.acervo_arquivos (id, banca, evento, tipo, categoria, status) values (90, 'cebraspe', 'E24', 'edital_abertura', 'edital', 'extraido')");
$er = new \DizTudo\Repository\EditaisRepository($central);
$estr = \DizTudo\Domain\RegrasEdital::estrutura(['cargo' => 'Analista Judiciário', 'disciplinas' => [
    ['nome' => 'Língua Portuguesa', 'bloco' => 'basicos', 'nomeBloco' => 'Conhecimentos Básicos', 'questoes' => 20, 'topicos' => ['Crase']],
    ['nome' => 'Noções de Direito Administrativo', 'bloco' => 'especificos', 'questoes' => 30, 'topicos' => ['Atos', 'Licitações']]]], $tx->paraReconhecer());
$er->gravar('90', $estr);
$er->gravar('90', $estr);   // regravar substitui
$lida = $er->buscar('90', 'analista judiciario');
igual2([count($lida['blocos']), $lida['blocos'][1]['conteudos'][0]['disciplina'], $lida['blocos'][1]['conteudos'][0]['topicos'], (int)$central->one('select count(*) as n from diztudo.edital_blocos')['n']],
    [2, 'adm', ['Atos', 'Licitações'], 2], 'estrutura do edital gravada, reconhecida e lida pela chave do cargo');
igual2($er->buscar('90', 'Outro cargo'), null, 'cargo sem estrutura gravada');
igual2(array_map(fn($x) => round($x, 2), $qr->pesosAssuntos('cebraspe', 'por', null)), ['p01' => 1.0], 'pesos dos assuntos pelo resumo');
igual2($central->one("select questoes_base from diztudo.acervo_arquivos where id = 1")['questoes_base'], 'cebraspe_antigas', 'central sabe a base de cada caderno');

$cand = $ir->candidatas('cebraspe', 'con', null, null, 10);
igual2([count($cand), $cand[0]['freq'], $cand[0]['ano'], str_starts_with($cand[0]['id'], 'cebraspe:')], [1, 3, 2024, true], 'candidatas: uma por família, frequência somada nas duas bases, a mais recente');
$cad = (new CadernoService($ir, $qr))->montar(['banca' => 'cebraspe', 'disciplina' => 'con', 'assunto' => null, 'desde' => null, 'n' => 5, 'criterio' => 'recorrentes']);
$q0 = $cad['questoes'][0] ?? [];
ok(($q0['vezes'] ?? 0) === 3 && ($q0['concurso'] ?? '') === 'STJ 2024' && str_contains((string)($q0['outras'] ?? ''), 'TRF 2016'), 'caderno: detalhes com concurso e onde mais foi cobrada (outra base)', json_encode($q0, JSON_UNESCAPED_UNICODE));
$cadP = (new CadernoService($ir, $qr))->montar(['banca' => 'cebraspe', 'disciplina' => 'por', 'assunto' => null, 'desde' => null, 'n' => 5, 'criterio' => 'assuntos']);
ok(($cadP['questoes'][0]['base'] ?? '') === 'Texto-base comum sobre crase', 'caderno: texto-base vem da base da questão');

// gabarito em base
$a->execute("update diztudo.acervo_itens set gabarito = null where evento = 'E24'");
$sg = $ir->semGabarito(10);
igual2(array_map(fn($l) => [(int)$l['id'], $l['questoes_base']], $sg), [[3, 'cebraspe']], 'sem gabarito: caderno e base');
$ir->definirGabarito('3', [1 => 'E', 2 => 'C'], 'cebraspe');
igual2((int)$a->one("select count(*) as n from diztudo.acervo_itens where evento = 'E24' and gabarito is not null")['n'], 2, 'gabarito gravado na base');

// rotação: em 2027, o concurso de 2017 sai da janela (limite 2017) e vai para a auxiliar
$bases27 = new BasesQuestoes(fn() => $central->query('select id, bancas, papel, janela_anos, ano_inicio, ano_fim, situacao from diztudo.questoes_bases'),
    fn(string $id) => $conexoes[$id] ?? null, 2027);
$famAntes = $fam($a, 'E17', 'con');
$rot = (new BasesService($central, $bases27, 2027))->rotacionar(fn() => null);
igual2([$rot['concursos'], $rot['questoes'], $rot['itens'], $rot['falhas']], [1, 3, 3, []], 'rotação: um concurso movido');
igual2((int)$a->one("select count(*) as n from diztudo.acervo_itens where evento = 'E17'")['n'], 0, 'rotação: apagado da principal só depois da cópia');
igual2((int)$b->one("select count(*) as n from diztudo.acervo_itens where evento = 'E17'")['n'], 3, 'rotação: itens na auxiliar');
igual2($fam($b, 'E17', 'con'), $famAntes, 'rotação: família preservada');
igual2($b->one("select bloco from diztudo.acervo_questoes where evento = 'E17' and disciplina = 'adm'")['bloco'], 'especificos', 'rotação: bloco preservado');
igual2($central->one("select questoes_base from diztudo.acervo_arquivos where id = 2")['questoes_base'], 'cebraspe_antigas', 'rotação: central aponta para a auxiliar');
$cand2 = $ir->candidatas('cebraspe', 'con', null, null, 10);
igual2([count($cand2), $cand2[0]['freq']], [1, 3], 'depois da rotação, a família continua com 3 concursos');
igual2((int)$a->one('select count(*) as n from diztudo.acervo_bases')['n'], 1, 'rotação: texto-base órfão saiu da principal; o usado por 2024 ficou');

// conferência que falha não apaga
$a->execute("insert into diztudo.acervo_questoes values (9, 1, 'cebraspe', 'E24', 2024, 'hx', 'con', 'c01')");
$b->execute("insert into diztudo.acervo_questoes values (9, 1, 'cebraspe', 'E24', 2024, 'outro', 'con', 'c01')");
$b->execute("create or replace function diztudo.trava() returns trigger language plpgsql as \$\$ begin new.hash := 'adulterado'; return new; end \$\$");
$b->execute('create trigger trava before insert or update on diztudo.acervo_questoes for each row execute function diztudo.trava()');
try { (new BasesService($central, $bases27, 2027))->moverConcurso('cebraspe', 'E24', $a, 'cebraspe_antigas', $b); ok(false, 'conferência diferente deveria falhar'); }
catch (\RuntimeException $e) { ok(str_contains($e->getMessage(), 'conferência'), 'rotação: conferência diferente lança erro'); }
igual2((int)$a->one("select count(*) as n from diztudo.acervo_itens where evento = 'E24'")['n'], 3, 'rotação: com conferência falha, nada sai da principal');

echo $falhas ? "\n$falhas de $total testes falharam\n" : "$total testes de integração passaram\n";
exit($falhas ? 1 : 0);
