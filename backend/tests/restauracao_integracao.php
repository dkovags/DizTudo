<?php
declare(strict_types=1);
// Restauração da central: exporta uma base com dados de exemplo (BackupDadosService), restaura numa base vazia
// (RestauracaoService, em mais de uma execução) e compara. Uso: DIZTUDO_TESTE_PG=postgresql://postgres@127.0.0.1:5433 php tests/restauracao_integracao.php
require __DIR__ . '/../src/bootstrap.php';

use DizTudo\Application\BackupDadosService;
use DizTudo\Application\RestauracaoService;
use DizTudo\Infra\Db\Migracao;
use DizTudo\Infra\Db\PdoDatabase;

$pg = getenv('DIZTUDO_TESTE_PG') ?: exit("defina DIZTUDO_TESTE_PG\n");
$falhas = 0; $total = 0;
$ok = function (bool $c, string $nome, string $det = '') use (&$falhas, &$total) { $total++; if (!$c) { $falhas++; echo "FALHOU: $nome" . ($det ? "\n  $det" : '') . "\n"; } };
$adm = new PdoDatabase("$pg/postgres?sslmode=disable");
foreach (['rest_origem', 'rest_destino'] as $b) { $adm->execute("drop database if exists $b with (force)"); $adm->execute("create database $b"); }
$adm->execute("do \$\$ begin if not exists (select 1 from pg_roles where rolname = 'diztudo_api') then create role diztudo_api; end if; end \$\$");
$pasta = __DIR__ . '/../migrations/restauracao';

// origem: o esquema da restauração com dados de exemplo
$o = new PdoDatabase("$pg/rest_origem?sslmode=disable");
$o->execute('create schema diztudo');
$o->transaction(function () use ($o, $pasta) {
    $o->execute('set local check_function_bodies = false');
    foreach (Migracao::comandos((string)file_get_contents("$pasta/central_esquema.sql")) as $c) if (trim($c) !== '') $o->execute($c);
});
foreach (Migracao::comandos((string)file_get_contents("$pasta/central_chaves.sql")) as $c) if (trim($c) !== '') $o->execute($c);
$o->execute("insert into diztudo.usuarios (id, email, nome) values ('11111111-1111-1111-1111-111111111111', 'a@b.c', 'Ana, \"A\"'), ('22222222-2222-2222-2222-222222222222', 'd@e.f', null)");
$o->execute("insert into diztudo.acervo_eventos (banca, codigo, nome, ano, cargos) select 'cebraspe', 'ev' || g, 'Evento ' || g, 2020, case when g % 3 = 0 then '[\"x\", {\"a\": 1}]'::jsonb end from generate_series(1, 1500) g");
$o->execute("insert into diztudo.documentos (sha256, banca, objeto, texto_armazenado) select md5(g::text), 'fcc', 'fcc/' || g || '.pdf', g % 2 = 0 from generate_series(1, 900) g");
$o->execute("insert into diztudo.tax_prep_pares (rotulo, texto, ocorrencias, origem, chaves, situacao, observacao) values ('r1', 'texto', 3, 'exato', '{adm:a01,\"con:c 02\"}', 'pendente', ''), ('r2', 'outro', 1, 'novo', '{}', 'proposto', null)");
$drive = new class {
    public array $arquivos = [];
    public function enviar(string $c, string $corpo): void { $this->arquivos[trim($c, '/')] = $corpo; }
    public function listar(string $p): array { return []; }
    public function lixeira(string $c): bool { return false; }
    public function baixar(string $c): string { return $this->arquivos[trim($c, '/')] ?? throw new RuntimeException("sem $c"); }
    public function listarSemCriar(string $p): array { $p = trim($p, '/') . '/'; $r = []; foreach (array_keys($this->arquivos) as $k) if (str_starts_with($k, $p)) $r[] = substr($k, strlen($p)); return $r; }
};
$exp = (new BackupDadosService($drive, ['central' => $o]))->exportarBanco('Backups/Banco/Diarias/2026-12-09');
$ok($exp['erros'] === [] || array_keys($exp['erros']) === ['central.acervo_armazenamentos'], 'exportação sem erros além da tabela cifrada', json_encode($exp['erros']));

// destino: base vazia preparada
$d = new PdoDatabase("$pg/rest_destino?sslmode=disable");
$d->execute('create schema diztudo');
$d->execute("create table public.restauracao (tabela text primary key, fase text, origem text, linhas bigint not null default 0, concluida boolean not null default false, erro text, atualizado_em timestamptz not null default now())");
$serv = new RestauracaoService($d, $drive, $pasta);
$ok(!$serv->pendente(), 'sem a linha de controle, a base não está em restauração');
$d->execute("insert into public.restauracao (tabela, fase, origem) values ('_controle', 'esquema', 'DizTudo/Backups/Banco/Diarias/2026-12-09/central')");
$ok($serv->pendente(), 'com a linha de controle, está em restauração');
$r1 = $serv->executar(0, fn($m) => null);   // tempo zero: só o esquema e o primeiro lote
$ok($r1['fase'] === 'dados', 'primeira execução: esquema aplicado, dados pela metade', json_encode($r1));
$voltas = 0;
do { $r = $serv->executar(60, fn($m) => null); } while ($r['fase'] !== 'concluida' && ++$voltas < 20 && !$r['erros']);
$ok($r['fase'] === 'concluida' && !$serv->pendente(), 'restauração concluída', json_encode($r));
$cmp = fn(string $sql) => [$o->query($sql), $d->query($sql)];
foreach (['select count(*) as n from diztudo.acervo_eventos', 'select count(*) as n from diztudo.documentos', 'select count(*) as n from diztudo.usuarios'] as $q) {
    [$a, $b] = $cmp($q); $ok($a === $b, "mesma contagem: $q", json_encode([$a, $b]));
}
[$a, $b] = $cmp("select codigo, cargos::text as c from diztudo.acervo_eventos where cargos is not null order by id limit 3");
$ok($a === $b, 'jsonb volta como jsonb (não como texto)', json_encode([$a, $b]));
[$a, $b] = $cmp("select rotulo, chaves::text as c, observacao, observacao is null as nulo from diztudo.tax_prep_pares order by id");
$ok($b[0]['c'] === $a[0]['c'] && $b[1]['c'] === '{}', 'arrays de texto preservados', json_encode([$a, $b]));
[$a, $b] = $cmp("select nome from diztudo.usuarios order by email");
$ok($a === $b, 'texto com vírgula e aspas, e null', json_encode([$a, $b]));
[$a, $b] = $cmp("select count(*) filter (where texto_armazenado) as n from diztudo.documentos");
$ok($a === $b, 'booleanos', json_encode([$a, $b]));
$d->execute("insert into diztudo.documentos (sha256, banca, objeto) values ('novo', 'fcc', 'fcc/novo.pdf')");
$ok((int)$d->one("select id from diztudo.documentos where sha256 = 'novo'")['id'] === 901, 'identidade continua depois do maior id');
$ok((int)$d->one("select count(*) as n from pg_constraint c join pg_namespace n on n.oid = c.connamespace where n.nspname = 'diztudo' and contype = 'f'")['n'] > 0, 'chaves estrangeiras criadas no fim');
$d->execute("delete from diztudo.acervo_eventos where codigo in ('ev7', 'ev8')");
$n = $serv->complementar('DizTudo/Backups/Banco/Diarias/2026-12-09/central', 'acervo_eventos', "r.codigo in ('ev7', 'ev8', 'ev9')");
$ok($n === 1500 && (int)$d->one("select count(*) as n from diztudo.acervo_eventos")['n'] === 1500
    && $d->one("select nome from diztudo.acervo_eventos where codigo = 'ev7'")['nome'] === 'Evento 7', 'complemento traz só as linhas do filtro que faltavam');
$adm->execute('drop database rest_origem with (force)');
$adm->execute('drop database rest_destino with (force)');
echo $falhas ? "\n$falhas de $total testes falharam\n" : "$total testes de restauração passaram\n";
exit($falhas ? 1 : 0);
