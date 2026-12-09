<?php
declare(strict_types=1);

// Backups no Drive além dos PDFs, com Postgres local e um Drive de mentira (em memória):
//   DIZTUDO_TESTE_PG='postgresql://postgres@127.0.0.1:5433' php tests/backup_dados_integracao.php
require __DIR__ . '/../src/bootstrap.php';

use DizTudo\Application\BackupDadosService as B;
use DizTudo\Infra\Backup\SnapshotNeon;
use DizTudo\Infra\Db\PdoDatabase;

$pg = getenv('DIZTUDO_TESTE_PG') ?: exit("defina DIZTUDO_TESTE_PG\n");
$falhas = 0; $total = 0;
$ok = function (bool $c, string $nome, string $det = '') use (&$falhas, &$total) { $total++; if (!$c) { $falhas++; echo "FALHOU: $nome" . ($det ? "\n  $det" : '') . "\n"; } };
$sp = new DateTimeZone('America/Sao_Paulo');

// agenda
$seg = new DateTimeImmutable('2026-12-07 04:30', $sp);   // segunda
$ok(B::devidas([], $seg) === ['diaria', 'codigo', 'config'], 'segunda 4h30: uma exportação do banco (a diária), código, config', json_encode(B::devidas([], $seg)));
$ok(B::devidas(['diaria' => '2026-12-07', 'codigo' => '2026-12-07', 'config' => '2026-12-07'], $seg) === [], 'nada repete no mesmo dia');
$ok(B::devidas([], new DateTimeImmutable('2027-01-01 13:00', $sp)) === ['diaria', 'codigo', 'config'], 'dia 1, 13h: a diária, sem exportação mensal separada');
$ok(B::devidas([], new DateTimeImmutable('2026-12-08 01:00', $sp)) === [] && B::devidas([], new DateTimeImmutable('2026-12-08 19:00', $sp)) === ['diaria', 'codigo', 'config'], 'sem cópias de 6 em 6 horas: nada antes das 2h, uma só depois');
$ok(array_column(B::destinosDoDia($seg), 'pasta') === ['Backups/Banco/Diarias/2026-12-07', 'Backups/Banco/Semanais/2026-12-07']
    && array_keys(B::destinosDoDia(new DateTimeImmutable('2027-02-01 03:00', $sp))) === ['diaria', 'semanal', 'mensal']
    && array_keys(B::destinosDoDia(new DateTimeImmutable('2026-12-09 03:00', $sp))) === ['diaria'], 'a exportação do dia também vale de semanal (segunda) e de mensal (dia 1)');

// snapshot do Neon às 15h, validade até 14h59 do dia seguinte
$chamadas = [];
$sn = new SnapshotNeon('chave-teste', ['p1' => 'b1', 'p2' => 'b2'], function (string $url, string $chave) use (&$chamadas) { $chamadas[] = $url; return str_contains($url, 'p2') ? [422, '{"code":"SNAPSHOTS_LIMIT_EXCEEDED","message":"snapshots limit exceeded"}'] : [201, '{}']; });
$r = $sn->tirar(new DateTimeImmutable('2026-12-06 15:05', $sp));
$ok($r['p1'] === 'ok' && $r['p2'] === 'ok (já existia)', 'snapshot: 422 de limite = o de hoje já existe');
$ok(str_contains($chamadas[0], 'expires_at=2026-12-07T17%3A59%3A00Z') && str_contains($chamadas[0], 'name=diario-2026-12-06'), 'snapshot vence às 14h59 do dia seguinte', $chamadas[0]);
$marca = tempnam(sys_get_temp_dir(), 'snap');
$ok(!SnapshotNeon::devido($marca, new DateTimeImmutable('2026-12-06 14:59', $sp)) && SnapshotNeon::devido($marca, new DateTimeImmutable('2026-12-06 15:00', $sp)), 'snapshot só a partir das 15h');
file_put_contents($marca, '2026-12-06');
$ok(!SnapshotNeon::devido($marca, new DateTimeImmutable('2026-12-06 18:00', $sp)), 'snapshot uma vez por dia');
unlink($marca);

// Drive de mentira
$drive = new class {
    public array $arquivos = [];
    public function enviar(string $c, string $corpo): void { $this->arquivos[trim($c, '/')] = $corpo; }
    public function listar(string $pasta): array { $p = trim($pasta, '/') . '/'; $r = []; foreach (array_keys($this->arquivos) as $k) if (str_starts_with($k, $p)) $r[explode('/', substr($k, strlen($p)))[0]] = 1; return array_keys($r); }
    public function lixeira(string $c): bool { $c = trim($c, '/'); $n = 0; foreach (array_keys($this->arquivos) as $k) if ($k === $c || str_starts_with($k, "$c/")) { unset($this->arquivos[$k]); $n++; } return $n > 0; }
};

// exportação do banco
$adm = new PdoDatabase("$pg/postgres?sslmode=disable");
$adm->execute('drop database if exists backup_teste with (force)');
$adm->execute('create database backup_teste');
$db = new PdoDatabase("$pg/backup_teste?sslmode=disable");
$db->execute('create schema diztudo');
$db->execute('create table diztudo.acervo_arquivos (id int primary key, nome text, texto text, ativo boolean, extra jsonb)');
$db->execute("insert into diztudo.acervo_arquivos select g, 'arq ' || g || ', \"x\"', repeat('t', 100), g % 2 = 0, '{\"a\":1}' from generate_series(1, 12001) g");
$db->execute('create table diztudo.vazia (x int)');
$db->execute("create table diztudo.acervo_armazenamentos (banca text primary key, chave text, segredo text)");
$db->execute("insert into diztudo.acervo_armazenamentos values ('aocp', 'nak_x', 'nsk_segredo')");
$svc = new B($drive, ['central' => $db]);
$drive->enviar('DizTudo/Backups/Banco/6h/00h/central/acervo_armazenamentos.csv.gz', 'aberto');
$kExp = B::gerarChaves();
$r = $svc->exportarBanco('Backups/Banco/6h/00h', $kExp['publica']);
$ok($r['tabelas'] === 3 && $r['linhas'] === 12002 && $r['erros'] === [], 'exporta todas as tabelas em lotes', json_encode($r));
$cif = $drive->arquivos['DizTudo/Backups/Banco/6h/00h/central/acervo_armazenamentos.csv.gz.cifrado'] ?? '';
$ok(!isset($drive->arquivos['DizTudo/Backups/Banco/6h/00h/central/acervo_armazenamentos.csv.gz']), 'cópia aberta antiga vai para a lixeira');
$ok($cif !== '' && !str_contains($cif, 'nsk_segredo') && str_contains(gzdecode(B::decifrar($cif, $kExp['privada'])), 'nsk_segredo'), 'tabela com credenciais vai cifrada');
$r0 = (new B($drive, ['central' => $db]))->exportarBanco('Backups/Banco/6h/06h');
$ok(isset($r0['erros']['central.acervo_armazenamentos']) && $r0['tabelas'] === 2, 'sem chave pública, a tabela com credenciais fica de fora e o resto segue');
$csv = gzdecode($drive->arquivos['DizTudo/Backups/Banco/6h/00h/central/acervo_arquivos.csv.gz']);
$linhas = explode("\n", trim($csv));
$ok($linhas[0] === 'id,nome,ativo,extra' && count($linhas) === 12002, 'texto fica de fora; cabeçalho e todas as linhas', $linhas[0]);
$ok(in_array($linhas[2], ['2,"arq 2, ""x""",t,"{""a"": 1}"', '2,"arq 2, ""x""",1,"{""a"": 1}"'], true),'CSV com aspas, booleano e json', $linhas[2]);
$ok(isset($drive->arquivos['DizTudo/Backups/Banco/6h/00h/central/_colunas.json']), 'colunas de cada tabela');
$r2 = $svc->exportarBanco(['Backups/Banco/Diarias/2026-12-07', 'Backups/Banco/Semanais/2026-12-07'], $kExp['publica']);
$ok($r2['tabelas'] === 3 && $r2['linhas'] === 12002 && isset($drive->arquivos['DizTudo/Backups/Banco/Semanais/2026-12-07/central/_colunas.json'])
    && $drive->arquivos['DizTudo/Backups/Banco/Diarias/2026-12-07/central/acervo_arquivos.csv.gz'] === $drive->arquivos['DizTudo/Backups/Banco/Semanais/2026-12-07/central/acervo_arquivos.csv.gz'],
    'uma leitura do banco, duas pastas de destino', json_encode($r2));
foreach (array_keys($drive->arquivos) as $k) if (str_contains($k, '/2026-12-07/')) unset($drive->arquivos[$k]);

// retenção
foreach (['2026-11-29', '2026-11-30', '2026-12-01', '2026-12-02', '2026-12-03', '2026-12-04', '2026-12-05', '2026-12-06', '2026-12-07'] as $d) $drive->enviar("DizTudo/Backups/Banco/Diarias/$d/central/t.csv.gz", 'x');
$ok($svc->reter('Backups/Banco/Diarias', 7) === 2 && $drive->listar('DizTudo/Backups/Banco/Diarias')[0] === '2026-12-01', 'retenção: as 7 mais recentes');

// config.php cifrado
$k = B::gerarChaves();
$cfg = tempnam(sys_get_temp_dir(), 'cfg');
file_put_contents($cfg, "<?php return ['segredo' => 'abc'];");
$r1 = $svc->config($cfg, $k['publica'], '', '2026-12-06', false);
$r2 = $svc->config($cfg, $k['publica'], $r1['hash'], '2026-12-07', false);
$cifrado = $drive->arquivos['DizTudo/Backups/Config/2026-12-06.php.cifrado'] ?? '';
$ok($r1['enviado'] && !$r2['enviado'] && !str_contains($cifrado, 'abc'), 'config: cifrado, só quando muda');
$ok(B::decifrar($cifrado, $k['privada']) === "<?php return ['segredo' => 'abc'];", 'config: a chave privada abre');
try { B::decifrar($cifrado, B::gerarChaves()['privada']); $ok(false, 'outra chave não abre'); } catch (RuntimeException) { $ok(true, 'outra chave não abre'); }
unlink($cfg);

// git bundle
$repo = sys_get_temp_dir() . '/dz_repo_' . getmypid();
exec('git init -q ' . escapeshellarg($repo) . ' && git -C ' . escapeshellarg($repo) . ' -c user.email=t@t -c user.name=t commit -q --allow-empty -m um');
$b1 = $svc->bundle($repo, '', '2026-12-06');
$b2 = $svc->bundle($repo, $b1['refs'], '2026-12-07');
$ok($b1['enviado'] && !$b2['enviado'] && str_starts_with($drive->arquivos['DizTudo/Backups/Codigo/2026-12-06.bundle'], '# v2 git bundle'), 'bundle: enviado e só quando muda');
exec('rm -rf ' . escapeshellarg($repo));
$adm->execute('drop database if exists backup_teste with (force)');

echo $falhas ? "\n$falhas de $total testes falharam\n" : "$total testes de backup passaram\n";
exit($falhas ? 1 : 0);
