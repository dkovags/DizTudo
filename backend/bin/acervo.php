<?php
declare(strict_types=1);

// Acervo de provas da Cebraspe (para o cron do cPanel):
//   php bin/acervo.php sondar            – confere o ambiente (pdftotext, acesso à banca e ao banco)
//   php bin/acervo.php catalogo          – copia o catálogo oficial de concursos e arquivos
//   php bin/acervo.php extrair [N]       – guarda o PDF e extrai o texto de até N arquivos pendentes (padrão 40)
//   php bin/acervo.php trabalhar [bancas] – catálogo uma vez por dia e extração do que couber; com uma banca (ou
//                                          várias separadas por vírgula, como vunesp,funrio,consulplan), só elas, com
//                                          trava própria: uma tarefa agendada por banca (ou grupo) roda em paralelo
//   Bancas: cebraspe pelo site oficial (2015 em diante) e pelo Estude Grátis (até 2014); fgv e quadrix pelos sites oficiais;
//   iades, ibgp, aocp e fundatec pelos sites oficiais (2020 em diante) e pelo Estude Grátis (até 2019); fcc pelo site
//   oficial (concursos de 2020 em diante, sem os cadernos) e pelo Estude Grátis (as provas, sem corte de ano); vunesp,
//   funrio, consulplan, idecan e ufg pelo Estude Grátis; cesgranrio e ibfc pelos
//   portais oficiais (concursos de 2023 em diante) e pelo Estude Grátis (os anteriores).
//   php bin/acervo.php backup [segundos] – copia para o Google Drive os PDFs ainda sem cópia (o Dropbox só com
//                                          backup_dropbox.ativo = true); o 'trabalhar' dispara esta tarefa nas janelas do backup
//   php bin/acervo.php carga-drive      – carga inicial do Google Drive: uma rodada de até 50 minutos por vez, disparada pelo
//                                          'trabalhar' a cada execução até não faltar nada; depois disso, só as janelas
//   php bin/acervo.php textos [bancas] [segundos] – leva para o armazenamento os textos ainda guardados no banco (o
//                                          'trabalhar' de cada banca também leva um pouco a cada execução)
//   php bin/acervo.php restaurar [segundos] – continua a restauração da central numa base nova (public.restauracao)
//   php bin/acervo.php manutencao – textos antigos para o armazenamento e órgãos dos eventos novos (o despachante dispara);
//                                          instala o pdftotext do Xpdf em ~/bin se faltar
//   php bin/acervo.php pdftotext – instala o pdftotext (se faltar) e mostra o extrator em uso
//   php bin/acervo.php chaves-config | decifrar-config <arquivo> – par de chaves do backup cifrado do config.php | abre uma cópia
//   php bin/acervo.php editais [n] – extrai na hora a estrutura de até n editais com a IA (a manutenção faz aos poucos)
//   php bin/acervo.php bases | rotacionar – tamanho das bases de questões | passa para a base auxiliar os concursos que
//                                          saíram da janela da principal (Cebraspe: 10 anos); mensal com questoes.rotacao_mensal
//   php bin/acervo.php piloto-fgv <arquivo_id> – classifica um único caderno com a base FGV pausada
//   php bin/acervo.php avaliar-ia [--modelo=claude-…] [--max-tokens=n] [--resumo] <arquivo_id>... – mede a IA da classificação
//                                          contra as classificações prontas (--modelo: Haiku, Sonnet ou Opus 5.5 com a mesma chave)
//   php bin/acervo.php resumo
require __DIR__ . '/../src/bootstrap.php';

use DizTudo\App;
use DizTudo\Application\AcervoService;
use DizTudo\Application\BackupService;
use DizTudo\Application\BasesService;
use DizTudo\Application\ClassificacaoService;
use DizTudo\Application\Config;
use DizTudo\Domain\RegrasAcervo;
use DizTudo\Infra\Armazenamento\Depositos;
use DizTudo\Infra\Db\BasesQuestoes;
use DizTudo\Infra\Cebraspe\ClienteCebraspe;
use DizTudo\Infra\Cesgranrio\ClienteCesgranrio;
use DizTudo\Infra\Fgv\ClienteFgv;
use DizTudo\Infra\EstudeGratis\ClienteEstudeGratis;
use DizTudo\Infra\Ibfc\ClienteIbfc;
use DizTudo\Infra\Fcc\ClienteFcc;
use DizTudo\Infra\Iades\ClienteIades;
use DizTudo\Infra\Ibgp\ClienteIbgp;
use DizTudo\Infra\Aocp\ClienteAocp;
use DizTudo\Infra\Fundatec\ClienteFundatec;
use DizTudo\Infra\Pdf\ExtratorPdf;
use DizTudo\Infra\Quadrix\ClienteQuadrix;
use DizTudo\Repository\AcervoRepository;
use DizTudo\Repository\BackupRepository;
use DizTudo\Repository\QuestoesRepository;
use DizTudo\Repository\ItensRepository;

$cmd = $argv[1] ?? 'resumo';
// backup dos PDFs em duas janelas por dia (9h e 21h, hora do servidor), cada uma até acabar o que falta ou até 4 horas;
// os backups dos dados do banco seguem na manutenção (6 em 6 horas, diário, semanal)
const BACKUP_HORAS = [9, 21];
const BACKUP_SEGUNDOS = 4 * 3600;
// carga inicial do Google Drive (08/12/2026): roda sem esperar as janelas, em rodadas curtas (um processo parado ou encerrado
// pela hospedagem não segura a fila: a execução seguinte do 'trabalhar' retoma). Ao terminar grava a marca e não volta mais.
const CARGA_SEGUNDOS = 50 * 60;
$marcaCargaDrive = __DIR__ . '/../acervo_carga_gdrive_concluida.txt';
$janelaBackup = date('Y-m-d') . ' ' . date('G') . 'h';
$marcaJanela = __DIR__ . '/../acervo_backup_janela.txt';
$log = fn(string $m) => print(date('Y-m-d H:i:s') . " $m\n");
if ($cmd === 'chaves-config') {   // par de chaves do backup cifrado do config.php: a privada aparece só aqui, uma vez
    $k = \DizTudo\Application\BackupDadosService::gerarChaves();
    echo "\nChave PÚBLICA (vai no config.php, em backup_gdrive → chave_publica):\n  {$k['publica']}\n\n";
    echo "Chave PRIVADA (imprima e guarde num pen drive; NÃO fica no servidor nem no Drive; sem ela as cópias não abrem):\n  {$k['privada']}\n\n";
    exit(0);
}
if ($cmd === 'decifrar-config') {   // php bin/acervo.php decifrar-config <arquivo.cifrado> (pede a chave privada; mostra o config.php)
    $arq = $argv[2] ?? '';
    if (!is_file($arq)) { fwrite(STDERR, "uso: php bin/acervo.php decifrar-config <arquivo.php.cifrado>\n"); exit(1); }
    fwrite(STDERR, 'Chave privada: ');
    echo \DizTudo\Application\BackupDadosService::decifrar((string)file_get_contents($arq), trim((string)fgets(STDIN)));
    exit(0);
}
if ($cmd === 'backup-desmarcar') {   // sem trava nem banco: tira a marca do dia de uma tarefa de backup (roda de novo na manutenção)
    $arq = __DIR__ . '/../backup_dados.json';
    $m = json_decode((string)@file_get_contents($arq), true) ?: [];
    $t = (string)($argv[2] ?? '');
    $log("backup-desmarcar $t: " . ($m[$t] ?? 'sem marca'));
    unset($m[$t]);
    file_put_contents($arq, json_encode($m));
    exit(0);
}
if ($cmd === 'pdftotext') {   // sem trava nem banco: instala o pdftotext do Xpdf (se faltar) e mostra o extrator em uso
    $log('pdftotext: ' . json_encode(\DizTudo\Infra\Pdf\InstaladorPdftotext::padrao()->garantir(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $log('extrator: ' . ExtratorPdf::doServidor()->descricao());
    exit(0);
}
$soBanca = ($cmd === 'trabalhar' && isset($argv[2])) ? $argv[2] : null;
$listaBancas = $soBanca !== null ? explode(',', $soBanca) : [];
foreach ($listaBancas as $b) if (!in_array($b, RegrasAcervo::BANCAS, true)) { $log("banca desconhecida: $b"); exit(1); }
// Dispara em segundo plano as bancas listadas em acervo_disparar.txt (gravada a cada execução a partir do banco), antes de
// abrir a trava e qualquer conexão, para o processo filho não herdar nada. Cada banca tem a própria trava: se ela já está
// rodando, o filho sai na hora.
if ($cmd === 'trabalhar' && function_exists('exec') && getenv('DIZTUDO_FILHO') !== '1') {   // um filho nunca dispara outros
    // cada disparo que o servidor recusar (limite de processos da conta, por exemplo) fica em acervo_disparo.log
    $disparar = function (string $args, string $arqLog): void {
        if (is_file($arqLog) && filesize($arqLog) > 2_000_000) rename($arqLog, "$arqLog.1");
        $saida = [];
        $codigo = 0;
        exec('DIZTUDO_FILHO=1 nohup ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . " $args"
            . ' >> ' . escapeshellarg($arqLog) . ' 2>&1 < /dev/null &', $saida, $codigo);
        if ($codigo !== 0) @file_put_contents(__DIR__ . '/../acervo_disparo.log', date('Y-m-d H:i:s') . " disparo recusado ($codigo): $args\n", FILE_APPEND);
    };
    // backup e manutenção primeiro: com processos parados ocupando a conta, os últimos disparos são os que o servidor
    // recusa, e foi assim que o backup ficou sem rodar desde 11h05 de 07/12 enquanto as bancas seguiam
    $marcaBackup = __DIR__ . '/../acervo_backup_ativo.txt';
    $backupAtivo = is_file($marcaBackup) && trim((string)file_get_contents($marcaBackup)) === '1';
    if ($backupAtivo && !is_file($marcaCargaDrive)) {
        // carga inicial do Drive em andamento: uma rodada por vez (trava própria); as janelas esperam ela acabar
        $disparar('carga-drive', __DIR__ . '/../acervo_carga_gdrive.log');
    } else {
        $naJanela = in_array((int)date('G'), BACKUP_HORAS, true) && trim((string)@file_get_contents($marcaJanela)) !== $janelaBackup;
        if ($naJanela && $backupAtivo) $disparar('backup', __DIR__ . '/../acervo_backup.log');
    }
    // manutenção em processo próprio (trava própria): textos antigos para o armazenamento e órgãos/concursos do catálogo,
    // sem disputar tempo com a coleta das bancas
    $disparar('manutencao', __DIR__ . '/../acervo_manutencao.log');
    $listaDisparo = __DIR__ . '/../acervo_disparar.txt';
    foreach (is_file($listaDisparo) ? array_filter(array_map('trim', file($listaDisparo))) : [] as $b) {
        if (!in_array($b, RegrasAcervo::BANCAS, true) || in_array($b, $listaBancas, true)) continue;
        $disparar('trabalhar ' . escapeshellarg($b), __DIR__ . "/../acervo_$b.log");
    }
    // carga das questões nas bases (sem IA), por último: se o servidor recusar um disparo, que seja este. Três processos em
    // paralelo, um por grupo de bases (cada base é um servidor próprio no Neon): Cebraspe (principal e antigas), FCC e as
    // demais; cada um separa também os pendentes das suas bancas. Quando uma rodada acha tudo vazio (separação, carga e
    // classificações prontas), grava acervo_carga_vazia_<grupo>.txt e o grupo só volta a ser disparado uma hora depois.
    foreach (['cebraspe', 'fcc', 'outras'] as $grupoCarga) {
        $marcaCargaVazia = __DIR__ . "/../acervo_carga_vazia_$grupoCarga.txt";
        if (!is_file($marcaCargaVazia) || filemtime($marcaCargaVazia) < time() - 3600) $disparar("carregar $grupoCarga", __DIR__ . "/../acervo_carga_$grupoCarga.log");
    }
}
// backup: a trava tem "geração" (acervo_backup_geracao.txt). Se o dono da trava parou e não dá para encerrá-lo (sem ps
// ou sem permissão, como no CageFS do cPanel), passada a janela e mais 30 minutos da hora gravada nela a geração avança e a rodada segue
// numa trava nova; o processo parado fica sem efeito.
$geracaoBackup = __DIR__ . '/../acervo_backup_geracao.txt';
$grupoTrava = $cmd === 'carregar' ? '_' . preg_replace('/[^a-z]/', '', (string)($argv[2] ?? 'todas')) : '';
$nomeTrava = fn() => sys_get_temp_dir() . '/diztudo_acervo' . (in_array($cmd, ['backup', 'carga-drive', 'manutencao', 'carregar', 'reabrir-revisao', 'reabrir-pacotes'], true) ? "_$cmd$grupoTrava" : ($soBanca ? '_' . str_replace(',', '_', $soBanca) : ''))
    . ($cmd === 'backup' ? '_g' . (int)@file_get_contents($geracaoBackup) : '') . '.lock';
$trava = fopen($nomeTrava(), 'c+');
if (!flock($trava, LOCK_EX | LOCK_NB) && $cmd === 'backup') {
    $desde = (int)stream_get_contents($trava, 20, 0);
    if ($desde > 0 && time() - $desde > BACKUP_SEGUNDOS + 1800) {
        $g = (int)@file_get_contents($geracaoBackup) + 1;
        @file_put_contents($geracaoBackup, (string)$g);
        $log('trava do backup presa desde ' . date('d/m H:i', $desde) . "; segue na geração $g");
        $trava = fopen($nomeTrava(), 'c+');
    }
}
if (!flock($trava, LOCK_EX | LOCK_NB)) {
    // trava presa: um processo do mesmo comando (e da mesma banca) rodando há mais de 3 horas está parado (uma conexão que
    // nunca respondeu, por exemplo) e impede todos os seguintes. Ele é encerrado e a trava, retomada. Uma rodada normal
    // dura minutos. Sem ps ou sem permissão, segue como antes.
    // o backup tem limite de tempo próprio (a janela, até 4 horas): meia hora além dela já é processo parado
    $presos = processosPresos($cmd . ($soBanca ? " $soBanca" : ''), $cmd === 'backup' ? BACKUP_SEGUNDOS + 1800 : 3 * 3600);
    foreach ($presos as [$pid, $seg]) {
        $morto = function_exists('posix_kill') ? @posix_kill($pid, 9) : (@exec('kill -9 ' . (int)$pid) !== false);
        $log("trava presa: processo $pid (" . intdiv($seg, 60) . ' min) ' . ($morto ? 'encerrado' : 'não pôde ser encerrado'));
    }
    if ($presos) sleep(2);
    if (!$presos || !flock($trava, LOCK_EX | LOCK_NB)) { $log('outra execução em andamento'); exit(0); }
}
ftruncate($trava, 0); fwrite($trava, (string)time()); fflush($trava);

/**
 * Processos deste script com os argumentos dados (ex.: "trabalhar idecan") rodando há mais de $seg segundos, exceto este.
 * @return list<array{0:int, 1:int}> [pid, segundos]
 */
function processosPresos(string $args, int $seg): array
{
    if (!function_exists('exec')) return [];
    $saida = [];
    @exec('ps -eo pid=,etimes=,args= 2>/dev/null', $saida);
    $r = [];
    $alvo = 'acervo.php ' . trim($args);
    foreach ($saida as $linha) {
        if (!preg_match('/^\s*(\d+)\s+(\d+)\s+(.*)$/', $linha, $m)) continue;
        if ((int)$m[1] === getmypid() || (int)$m[2] < $seg) continue;
        if (!str_ends_with(rtrim($m[3]), $alvo)) continue;   // o mesmo comando e a mesma banca, nada além
        $r[] = [(int)$m[1], (int)$m[2]];
    }
    return $r;
}

$config = Config::carregar(__DIR__ . '/../config/config.php');
$db = App::conectar($config);
// Base nova em restauração (09/12/2026): enquanto public.restauracao não chegar a "concluida", nenhuma tarefa mexe no banco;
// o cron só continua a restauração de onde parou. Só um processo por vez (trava em arquivo).
$restauracao = new \DizTudo\Application\RestauracaoService($db, BackupService::gdrive($config, __DIR__ . '/../config') ?? new \stdClass(),
    __DIR__ . '/../migrations/restauracao');
if ($cmd === 'operario' && $restauracao->pendente()) { $log('restauração da central em andamento: operário parado nesta rodada'); exit(0); }
if ($cmd === 'complementar-eventos') {   // eventos que faltaram na restauração da central (PD0028), de outras exportações
    $orfaos = "(r.banca, r.codigo) in (select a.banca, a.evento from diztudo.acervo_arquivos a where not exists (select 1 from diztudo.acervo_eventos e where e.banca = a.banca and e.codigo = a.evento))
        or r.id in (select c.evento_id from diztudo.cargos c where c.evento_id is not null and not exists (select 1 from diztudo.acervo_eventos e where e.id = c.evento_id))";
    $contar = fn() => (int)$db->one("select count(distinct (a.banca, a.evento)) as n from diztudo.acervo_arquivos a where not exists (select 1 from diztudo.acervo_eventos e where e.banca = a.banca and e.codigo = a.evento)")['n'];
    $antes = $contar();
    $res = ['faltavam' => $antes];
    foreach (['Backups/Banco/6h/00h', 'Backups/Banco/Diarias/2026-12-08', 'Backups/Banco/6h/18h', 'Backups/Banco/Semanais/2026-12-07', 'Backups/Banco/Diarias/2026-12-07'] as $p) {
        if ($contar() === 0) break;
        try { $restauracao->complementar("DizTudo/$p/central", 'acervo_eventos', $orfaos); $res[$p] = $contar(); }
        catch (\Throwable $e) { $res[$p] = 'erro: ' . mb_substr($e->getMessage(), 0, 150); }
    }
    $res['faltam'] = $contar();
    $db->execute("insert into public.restauracao (tabela, fase, erro) values ('_complemento', 'eventos', ?) on conflict (tabela) do update set erro = excluded.erro, atualizado_em = now()", [json_encode($res, JSON_UNESCAPED_UNICODE)]);
    $log('complemento: ' . json_encode($res, JSON_UNESCAPED_UNICODE));
    exit($res['faltam'] === 0 ? 0 : 1);
}
if ($cmd === 'restaurar' || $restauracao->pendente()) {
    $trava = fopen(__DIR__ . '/../restauracao.lock', 'c');
    if (!$trava || !flock($trava, LOCK_EX | LOCK_NB)) { $log('restauração: outro processo já está rodando'); exit(0); }
    if (BackupService::gdrive($config, __DIR__ . '/../config') === null) { $log('restauração: Google Drive não configurado'); exit(1); }
    $seg = (int)($cmd === 'restaurar' ? ($argv[2] ?? 1500) : 240);
    $r = $restauracao->executar($seg, $log);
    $log('restauração: ' . json_encode($r, JSON_UNESCAPED_UNICODE));
    exit($r['erros'] && $r['fase'] !== 'concluida' ? 1 : 0);
}
$repo = new AcervoRepository($db);
// Armazenamento por banca (config.php e diztudo.acervo_armazenamentos): ver Depositos.
['armazenamentos' => $armazenamentos, 'disparar' => $disparar, 'prioridades' => $prioridadesRegistro] = Depositos::montar($config, $repo);
// Cebraspe, FCC e FGV têm o primeiro depósito no config.php (não no banco) e rodavam todas no processo principal: assim não
// tinham prioridade própria nem chegavam à classificação das questões (que só a tarefa de uma banca faz). Agora também têm
// tarefa própria; acervo.tarefas_proprias ajusta a lista.
foreach ((array)$config->get('acervo.tarefas_proprias', ['cebraspe', 'fcc', 'fgv']) as $b) {
    if (in_array($b, RegrasAcervo::BANCAS, true) && isset($armazenamentos[$b])) $disparar[$b] = $b;
}
// Prioridade de CPU entre as tarefas (de 1 a 3; 3 = maior). Todas dividem a mesma cota de CPU da hospedagem, e a extração
// dos PDFs (pdftotext, filho deste processo) herda a prioridade. Padrão: Cebraspe 3, FCC 2, demais bancas, backup e
// manutenção 1; o processo principal (que pega pendências de qualquer banca) fica com 2. Vem do registro dos armazenamentos (coluna prioridade); acervo.prioridades no config.php sobrepõe.
if ($cmd !== 'operario' && function_exists('proc_nice')) {
    $cfgPrio = $config->get('acervo.prioridades', []);   // config.php sobrepõe o registro (acervo_armazenamentos.prioridade)
    $prioridades = (is_array($cfgPrio) ? $cfgPrio : []) + $prioridadesRegistro + ['cebraspe' => 3, 'fcc' => 2];
    $p = $cmd === 'trabalhar' && $soBanca === null ? 2 : (int)($soBanca !== null && count($listaBancas) === 1 ? ($prioridades[$listaBancas[0]] ?? 1) : 1);
    $p = max(1, min(3, $p));
    if ($p < 3) @proc_nice((3 - $p) * 5);   // 3 → nice 0; 2 → 5; 1 → 10
}
@file_put_contents(__DIR__ . '/../acervo_disparar.txt', implode("\n", array_values($disparar)));
// Texto extraído (editais, provas e gabaritos) no armazenamento, ao lado do PDF; acervo.editais_no_armazenamento = false mantém os editais no banco.
$repo->usarArmazenamento($armazenamentos, (bool)$config->get('acervo.editais_no_armazenamento', true));
// Disciplinas e assuntos do banco (migração 015); sem as tabelas, as constantes de RegrasQuestoes.
\DizTudo\Domain\RegrasQuestoes::usarTaxonomia(fn() => (new \DizTudo\Repository\TaxonomiaRepository($db))->carregar());
// Questões nas bases das bancas (registro no banco central, conexões em 'questoes_bases' no config.php).
$basesQ = BasesQuestoes::doConfig($config, $db);
$pdf = ExtratorPdf::doServidor();
// Operário externo ativo para a banca (aviso nos últimos 20 minutos; sem a tabela da migração 022, nenhum).
$operarioExterno = function (string $banca) use ($db): bool {
    try {
        return (bool)$db->one("select 1 as ok from diztudo.operarios where banca = ? and onde <> 'cpanel' and visto_em > now() - interval '20 minutes' limit 1", [$banca]);
    } catch (\Throwable) {
        return false;
    }
};
// Backups além dos PDFs (snapshot diário do Neon às 15h; banco, fontes e config.php cifrado no Drive): ver BackupDadosService
$backupsDados = function (callable $log) use ($config, $db, $basesQ): void {
    $sp = new \DateTimeZone('America/Sao_Paulo');
    $agora = new \DateTimeImmutable('now', $sp);
    $hoje = $agora->format('Y-m-d');
    $chaveNeon = (string)$config->get('neon.api_key', '');
    $marcaSnap = __DIR__ . '/../backup_snapshot.txt';
    if ($chaveNeon !== '' && \DizTudo\Infra\Backup\SnapshotNeon::devido($marcaSnap, $agora)) {
        $sn = (new \DizTudo\Infra\Backup\SnapshotNeon($chaveNeon))->tirar($agora);
        $log('snapshot do Neon: ' . json_encode($sn));
        try { $db->execute("insert into diztudo.backup_execucoes (tarefa, situacao, detalhe) values ('snapshot', ?, ?::jsonb)",
            [array_filter($sn, fn($v) => !str_starts_with($v, 'ok')) ? 'falhou' : 'ok', json_encode($sn)]); } catch (\Throwable) {}
        @file_put_contents($marcaSnap, $hoje);   // uma tentativa por dia; falhas ficam no histórico (backup_execucoes)
    }
    $drive = BackupService::gdrive($config, __DIR__ . '/../config');
    if ($drive === null) return;
    $arqMarca = __DIR__ . '/../backup_dados.json';
    $marca = json_decode((string)@file_get_contents($arqMarca), true) ?: [];
    $svc = new \DizTudo\Application\BackupDadosService($drive, ['central' => $db] + $basesQ->todas(), (string)$config->get('backup_gdrive.pasta', 'DizTudo'));
    $pub = (string)$config->get('backup_gdrive.chave_publica', '')
        ?: trim((string)@file_get_contents(\DizTudo\Controller\BackupGdriveController::arquivoChavePublica(__DIR__ . '/../config')));
    $registrar = function (string $tarefa, array $r) use ($db): void {
        $sit = !empty($r['erro']) || !empty($r['falha']) ? 'falhou' : (!empty($r['erros']) ? 'parcial' : 'ok');
        try { $db->execute('insert into diztudo.backup_execucoes (tarefa, situacao, detalhe) values (?, ?, ?::jsonb)', [$tarefa, $sit, json_encode($r, JSON_UNESCAPED_UNICODE)]); }
        catch (\Throwable) {}
    };
    foreach (\DizTudo\Application\BackupDadosService::devidas($marca, $agora) as $t) {
        try {
            if ($t === 'banco') {   // exportação completa só na segunda e no dia 1 (uma leitura vale para as duas pastas)
                $destinos = \DizTudo\Application\BackupDadosService::destinosDoDia($agora);
                $r = $svc->exportarBanco(array_column($destinos, 'pasta'), $pub);
                $r['destinos'] = array_keys($destinos);
                $r['apagadas'] = 0;
                foreach ($destinos as $d) $r['apagadas'] += $svc->reter($d['reter'], $d['guarda']);
            } elseif ($t === 'diferencial') {   // nos outros dias: só os blocos que mudaram desde a última semanal
                $base = $svc->ultimaCompleta();
                if ($base === null || !$svc->temBlocos($base)) {   // sem base com os blocos: uma completa agora vira a base (09/12/2026)
                    $r = $svc->exportarBanco("Backups/Banco/Semanais/$hoje", $pub);
                    $r['base_nova'] = "Backups/Banco/Semanais/$hoje";
                    $r['apagadas'] = $svc->reter('Backups/Banco/Semanais', 8);
                } else {
                    $r = $svc->exportarDiferencial("Backups/Banco/Diferenciais/$hoje", $base, $pub);
                    $r['apagadas'] = $svc->reter('Backups/Banco/Diferenciais', 7);
                }
            } elseif ($t === 'codigo') {
                $repo = (string)$config->get('backup_gdrive.repositorio', '');
                if ($repo === '') { $casa = getenv('HOME') ?: dirname(__DIR__, 4); $achados = glob(rtrim($casa, '/') . '/repositories/*iz*udo*', GLOB_ONLYDIR) ?: []; $repo = $achados[0] ?? ''; }
                if ($repo === '') { $r = ['erro' => 'repositório do cPanel não encontrado (backup_gdrive.repositorio)']; }
                else { $r = $svc->bundle($repo, (string)($marca['codigo_refs'] ?? ''), $hoje); $marca['codigo_refs'] = $r['refs']; if ($r['enviado']) $svc->reter('Backups/Codigo', 30); }
            } else {   // config
                $r = $pub === '' ? ['enviado' => false, 'motivo' => 'sem chave pública'] : $svc->config(__DIR__ . '/../config/config.php', $pub,
                    (string)($marca['config_hash'] ?? ''), $hoje, $agora->format('j') === '1');
                if (isset($r['hash'])) $marca['config_hash'] = $r['hash'];
                if (!empty($r['enviado'])) $svc->reter('Backups/Config', 12);
            }
            $marca[$t] = $hoje;
            @file_put_contents($arqMarca, json_encode($marca));
            $registrar($t, $r);
            $log("backup $t: " . json_encode($r, JSON_UNESCAPED_UNICODE));
        } catch (\Throwable $e) {
            $registrar($t, ['erro' => mb_substr($e->getMessage(), 0, 500)]);
            $log("backup $t: " . $e->getMessage());
        }
    }
};
$estruturaEditais = fn() => new \DizTudo\Application\EstruturaEditaisService(new \DizTudo\Repository\EditaisRepository($db), $repo,
    App::modelo($config, (int)$config->get('ia.editais_max_tokens', 32000)), (new \DizTudo\Repository\TaxonomiaRepository($db))->paraReconhecer(),
    (int)$config->get('ia.editais_diaria', 60), fn() => (new QuestoesRepository($db, $basesQ))->contarPedido(),
    function (string $banca, int $deposito, string $objeto) use (&$armazenamentos): string {
        if (!isset($armazenamentos[$banca][$deposito])) throw new \RuntimeException("depósito $banca/$deposito não configurado");
        return $armazenamentos[$banca][$deposito]->ler($objeto);
    });
$datasProva = fn() => new \DizTudo\Application\DatasProvaService(new \DizTudo\Repository\EditaisRepository($db), $repo);
$separacao = fn() => new \DizTudo\Application\SeparacaoService(new \DizTudo\Repository\SeparacaoRepository($db), $repo, new ItensRepository($db, $basesQ));
$servico = new AcervoService(new ClienteCebraspe(), $repo, $pdf, $armazenamentos, new ClienteFgv(), new ClienteEstudeGratis(), new ClienteQuadrix(),
    cesgranrio: new ClienteCesgranrio(), ibfc: new ClienteIbfc(), oficiais: ['fcc' => new ClienteFcc(), 'iades' => new ClienteIades(), 'ibgp' => new ClienteIbgp(), 'aocp' => new ClienteAocp(), 'fundatec' => new ClienteFundatec()]);
$marca = __DIR__ . '/../acervo_catalogo.txt';
@file_put_contents(__DIR__ . '/../acervo_backup_ativo.txt', (BackupService::dropbox($config, __DIR__ . '/../config') !== null
    || BackupService::gdrive($config, __DIR__ . '/../config') !== null) && (int)$config->get('backup_dropbox.segundos_processo', 540) > 0 ? '1' : '0');
// Trava interna do envio dos PDFs (a mesma para as janelas e a carga inicial do Drive), com a hora em que foi tomada
// gravada dentro. Se está ocupada há mais de BACKUP_SEGUNDOS + 30 minutos, o dono parou (em 07/12 às 22h07 um processo
// travou depois da conferência e segurou a carga inicial a noite toda): a geração avança e segue numa trava nova.
// Devolve [recurso, null] com a trava tomada ou [null, motivo].
$travaEnvio = function () use ($log): array {
    $geracao = __DIR__ . '/../acervo_backup_geracao.txt';
    $abrir = fn() => fopen(sys_get_temp_dir() . '/diztudo_backup_g' . (int)@file_get_contents($geracao) . '.lock', 'c+');
    $t = $abrir();
    if ($t && flock($t, LOCK_EX | LOCK_NB)) { ftruncate($t, 0); fwrite($t, (string)time()); fflush($t); return [$t, null]; }
    if (!$t) return [null, 'trava do envio não abriu'];
    // hora da trava interna; nas travas de antes desta versão (vazias), a hora gravada pela tarefa 'backup' da mesma geração
    $desde = (int)stream_get_contents($t, 20, 0);
    if ($desde <= 0) $desde = (int)@file_get_contents(sys_get_temp_dir() . '/diztudo_acervo_backup_g' . (int)@file_get_contents($geracao) . '.lock');
    if ($desde <= 0) $desde = (int)@filemtime(stream_get_meta_data($t)['uri']);
    if ($desde <= 0 || time() - $desde <= BACKUP_SEGUNDOS + 1800) return [null, 'envio em andamento desde ' . ($desde > 0 ? date('d/m H:i', $desde) : '?')];
    $g = (int)@file_get_contents($geracao) + 1;
    @file_put_contents($geracao, (string)$g);
    $log('trava do envio presa desde ' . date('d/m H:i', $desde) . "; segue na geração $g");
    $t = $abrir();
    if ($t && flock($t, LOCK_EX | LOCK_NB)) { ftruncate($t, 0); fwrite($t, (string)time()); fflush($t); return [$t, null]; }
    return [null, "trava da geração $g também ocupada"];
};
// Backup no Dropbox: só com o app configurado e autorizado; uma execução por vez (trava própria), com limite de tempo.
$backup = function (int $segundos) use ($config, $db, $armazenamentos, $log, $travaEnvio): array {
    // desde 08/12/2026 o backup dos PDFs é só no Google Drive; o Dropbox volta apenas com backup_dropbox.ativo = true
    $dropbox = $config->get('backup_dropbox.ativo', false) === true ? BackupService::dropbox($config, __DIR__ . '/../config') : null;
    $gdrive = BackupService::gdrive($config, __DIR__ . '/../config');
    $res = ['gdrive' => $gdrive === null ? 'não configurado ou sem autorização' : null, 'dropbox' => $dropbox === null ? 'não configurado ou sem autorização' : null];
    if (($dropbox === null && $gdrive === null) || $segundos <= 0) return $res;
    [$travaB, $motivo] = $travaEnvio();
    if (!$travaB) return $res + ['trava' => $motivo];
    $servicoB = new BackupService(new BackupRepository($db));
    $inicio = time();
    // com os dois destinos, metade do tempo para cada um (o Drive é o backup oficial; o Dropbox, o provisório)
    $fatia = $dropbox !== null && $gdrive !== null ? intdiv($segundos, 2) : $segundos;
    if ($gdrive !== null) {
        $gdrive = $gdrive->comTrava();   // as cópias dos PDFs ficam só leitura no Drive
        $pastaG = (string)$config->get('backup_gdrive.pasta', 'DizTudo');
        $paraleloG = max(1, (int)$config->get('backup_gdrive.paralelo', 6));
        // primeiro a conferência (até um quarto da janela): o que faltar ou mudar no Drive volta para a fila e é copiado agora
        try {
            $res['conferencia'] = $servicoB->conferirDrive($gdrive, $armazenamentos, $pastaG, intdiv($fatia, 4), $log, $paraleloG);
            $log('conferência do Drive: ' . json_encode($res['conferencia'], JSON_UNESCAPED_UNICODE));
        } catch (\Throwable $e) {
            $res['conferencia'] = ['erro' => $e->getMessage()];
            $log('conferência do Drive falhou: ' . $e->getMessage());
        }
        try {
            $mo = $servicoB->moverPorOrganizadora($gdrive, $pastaG, $log);
            if ($mo['movidos'] || $mo['reenviar']) $log('backup gdrive, pasta da organizadora: ' . json_encode($mo));
        } catch (\Throwable $e) { $log('backup gdrive, pasta da organizadora: ' . $e->getMessage()); }
        $rg = $servicoB->executar($gdrive, $armazenamentos, $pastaG, max(60, $fatia - (time() - $inicio)), $log, $paraleloG);
        if ($rg['enviados'] || $rg['falhas'] || $rg['parou']) $log('backup gdrive: ' . json_encode($rg, JSON_UNESCAPED_UNICODE));
        $res['gdrive'] = $rg;
    }
    if ($dropbox !== null) {
        $raiz = (string)$config->get('backup_dropbox.pasta', '/DizTudo');
        $resta = max(0, $segundos - (time() - $inicio));
        $re = $servicoB->reorganizar($dropbox, $raiz, $resta, $log);   // cópias da regra anterior vão para as subpastas primeiro
        if ($re['movidos'] || $re['reenviar']) $log('backup dropbox, reorganização: ' . json_encode($re));
        $r = $servicoB->executar($dropbox, $armazenamentos, $raiz, max(0, $segundos - (time() - $inicio)), $log,
            max(1, (int)$config->get('backup_dropbox.paralelo', 6)));
        if ($r['enviados'] || $r['falhas'] || $r['parou']) $log('backup dropbox: ' . json_encode($r, JSON_UNESCAPED_UNICODE));
        $res['dropbox'] = $r;
    }
    flock($travaB, LOCK_UN);
    return $res;
};

switch ($cmd) {
    case 'sondar':
        $log('extrator: ' . $pdf->descricao() . '; proc_open: ' . (function_exists('proc_open') ? 'sim' : 'não')
            . '; armazenamento: ' . (implode(', ', array_keys($armazenamentos)) ?: 'não'));
        foreach ($armazenamentos as $banca => $lista) foreach ($lista as $num => $s) {
            try { $s->guardar('sonda/ok.txt', 'ok ' . date('c'), 'text/plain'); $log("armazenamento $banca/$num: gravação ok, leitura " . ($s->existe('sonda/ok.txt') ? 'ok' : 'falhou')); }
            catch (\Throwable $e) { $log("armazenamento $banca/$num: " . $e->getMessage()); }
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
        $r = $servico->sincronizarOficial('fcc', $log, 3000, false);
        $log('catálogo fcc (site oficial): ' . json_encode(['eventos' => $r['eventos'], 'arquivos' => $r['arquivos'], 'falhas' => count($r['falhas'])]));
        file_put_contents($marca, 'catalogo-v4 ' . date('c'));
        break;
    case 'extrair':
        $log('processamento: ' . json_encode($servico->processar((int)($argv[2] ?? 40), $log), JSON_UNESCAPED_UNICODE));
        break;
    case 'operario':   // php bin/acervo.php operario <banca> [segundos] – só a fila da banca, em rodadas, fora da hospedagem (GitHub Actions)
        $b = (string)($argv[2] ?? '');
        if (!in_array($b, RegrasAcervo::BANCAS, true)) { $log("banca desconhecida: $b"); exit(1); }
        $fim = time() + max(120, (int)($argv[3] ?? 3000));
        $onde = getenv('DIZTUDO_OPERARIO') ?: 'github';
        $simult = max(1, (int)(getenv('DIZTUDO_SIMULTANEOS') ?: 8));
        $aviso = fn(?array $ultimo) => $db->execute('insert into diztudo.operarios (id, banca, onde, visto_em, ultimo) values (?, ?, ?, now(), ?::jsonb)
            on conflict (id) do update set visto_em = now(), ultimo = coalesce(excluded.ultimo, diztudo.operarios.ultimo)',
            ["$onde:$b", $b, $onde, $ultimo !== null ? json_encode($ultimo) : null]);
        $aviso(null);
        $log("operário $onde:$b: extrator " . $pdf->descricao());
        $total = ['pdfs' => 0, 'textos' => 0, 'falhas' => 0];
        $proc = null;
        while (($resta = $fim - time()) > 90) {
            $proc = $servico->processar(2000, $log, min(540, $resta - 60), $b, $simult);
            $log("processamento $b: " . json_encode($proc));
            foreach ($total as $k => $v) $total[$k] = $v + $proc[$k];
            $aviso($proc);
            if ($proc['pdfs'] + $proc['textos'] + $proc['falhas'] === 0) break;   // fila vazia: o cPanel retoma (e classifica)
        }
        $log("operário $onde:$b: " . json_encode($total));
        // fila vazia: o aviso deixa de valer na hora, para a tarefa do cPanel classificar sem esperar 20 minutos
        if ($proc !== null && $proc['pdfs'] + $proc['textos'] + $proc['falhas'] === 0) $db->execute('delete from diztudo.operarios where id = ?', ["$onde:$b"]);
        // GitHub Actions: diz ao fluxo se ainda há fila (ele dispara a rodada seguinte da banca; o agendamento do GitHub falha)
        $vazia = $proc !== null && $proc['pdfs'] + $proc['textos'] + $proc['falhas'] === 0;
        if (($saida = getenv('GITHUB_OUTPUT')) !== false && $saida !== '') @file_put_contents($saida, 'continuar=' . ($vazia || $proc === null ? '0' : '1') . "\n", FILE_APPEND);
        break;
    case 'trabalhar':
        // cópia dos logs, travas e processos no banco (migração 047), para consulta sem acesso ao servidor
        if ($soBanca === null && getenv('DIZTUDO_FILHO') !== '1') \DizTudo\Infra\ServidorLogs::publicar($db, __DIR__ . '/..');
        if ($soBanca !== null) {
            // Só estas bancas: catálogo de cada uma uma vez por dia (retomando de onde parou) e a fila só delas.
            $tempo = intdiv(240, count($listaBancas));
            foreach ($listaBancas as $b) {
                $marcaBanca = __DIR__ . "/../acervo_catalogo_$b.txt";
                $atual = is_file($marcaBanca) ? (string)file_get_contents($marcaBanca) : '';
                // catálogo completo há menos de um dia: só refaz se houver concursos marcados para revisitar (sem atualização além do
                // ciclo normal: 2 dias nos sites oficiais, 22 dias no agregador, que é revisitado a cada 20 dias)
                if (str_starts_with($atual, 'completo') && filemtime($marcaBanca) >= time() - 86400 && $repo->desatualizados($b, in_array($b, RegrasAcervo::AGREGADOR, true) ? 24 * 22 : 48) === 0) continue;
                $retomar = $atual !== '';
                $r = match (true) {
                    // site oficial (2015 em diante) e agregador (até 2014), dividindo o tempo
                    $b === 'cebraspe' => (function () use ($servico, $log, $tempo, $retomar) {
                        $o = $servico->sincronizarCatalogo($log, $tempo - intdiv($tempo, 3), $retomar);
                        $a = $servico->sincronizarAgregador('cebraspe', $log, intdiv($tempo, 3), $retomar);
                        return ['eventos' => $o['eventos'] + $a['eventos'], 'arquivos' => $o['arquivos'] + $a['arquivos'], 'falhas' => array_merge($o['falhas'], $a['falhas'])];
                    })(),
                    $b === 'fgv' => $servico->sincronizarFgv($log, $tempo, $retomar),
                    $b === 'quadrix' => $servico->sincronizarQuadrix($log, $tempo, $retomar),
                    // portal oficial (concursos recentes) e agregador (os antigos), dividindo o tempo
                    $b === 'cesgranrio', $b === 'ibfc' => (function () use ($servico, $b, $log, $tempo, $retomar) {
                        $o = $b === 'cesgranrio' ? $servico->sincronizarCesgranrio($log, intdiv($tempo, 3), $retomar) : $servico->sincronizarIbfc($log, intdiv($tempo, 3), $retomar);
                        $a = $servico->sincronizarAgregador($b, $log, $tempo - intdiv($tempo, 3), $retomar);
                        return ['eventos' => $o['eventos'] + $a['eventos'], 'arquivos' => $o['arquivos'] + $a['arquivos'], 'falhas' => array_merge($o['falhas'], $a['falhas'])];
                    })(),
                    // site oficial (concursos recentes) e agregador (os antigos), dividindo o tempo
                    $servico->temOficial($b) => (function () use ($servico, $b, $log, $tempo, $retomar) {
                        $o = $servico->sincronizarOficial($b, $log, intdiv($tempo, 2), $retomar);
                        $a = $servico->sincronizarAgregador($b, $log, $tempo - intdiv($tempo, 2), $retomar);
                        return ['eventos' => $o['eventos'] + $a['eventos'], 'arquivos' => $o['arquivos'] + $a['arquivos'], 'falhas' => array_merge($o['falhas'], $a['falhas'])];
                    })(),
                    default => $servico->sincronizarAgregador($b, $log, $tempo, $retomar),
                };
                $completo = !in_array('tempo esgotado', $r['falhas'], true);
                file_put_contents($marcaBanca, ($completo ? 'completo' : 'parcial') . ' ' . date('c'));
                $log("catálogo $b: " . json_encode(['eventos' => $r['eventos'], 'arquivos' => $r['arquivos'], 'falhas' => count($r['falhas']), 'completo' => $completo]));
            }
            // lotes em paralelo (downloads e armazenamento); acervo.simultaneos ajusta (a CPU da hospedagem é o limite: a extração é em sequência)
            // com um operário externo (GitHub Actions) ativo para a banca, a fila fica com ele (migração 022)
            if ($operarioExterno($soBanca)) {
                $filaVazia = !$repo->pendentes(1, array_keys($armazenamentos), true, $soBanca);
                $log("processamento $soBanca: com o operário externo" . ($filaVazia ? ' (fila vazia)' : ''));
            } else {
                $proc = $servico->processar(2000, $log, 540, $soBanca, max(1, (int)$config->get('acervo.simultaneos', 4)));
                $log("processamento $soBanca: " . json_encode($proc));
                $filaVazia = $proc['pdfs'] + $proc['textos'] + $proc['falhas'] === 0;
            }
            // fila da banca vazia: a tarefa ajuda a separar e classificar as questões dos cadernos (uma de cada vez)
            if ($filaVazia) {
                $travaQ = fopen(sys_get_temp_dir() . '/diztudo_questoes.lock', 'c');
                if ($travaQ && flock($travaQ, LOCK_EX | LOCK_NB)) {
                    [$modeloCls, $modeloIa] = App::modeloClassificacao($config);
                    $cls = new ClassificacaoService(new QuestoesRepository($db, $basesQ), $repo, $modeloCls, (int)$config->get('ia.classificacao_diaria', 400),
                        new ItensRepository($db, $basesQ), $basesQ, $modeloIa);
                    $log('questões: ' . json_encode($cls->processar($log, 420), JSON_UNESCAPED_UNICODE));
                    $g = $cls->completarGabaritos(20);
                    if ($g) $log("questões: gabarito encontrado para $g cadernos");
                }
            }
            if ($soBanca === 'cebraspe') {
                // uma vez por dia: tamanho das bases de questões; uma vez por mês (se ligado): rotação da janela de 10 anos
                $marcaBases = __DIR__ . '/../acervo_bases.txt';
                $feito = is_file($marcaBases) ? (string)file_get_contents($marcaBases) : '';
                if (!str_starts_with($feito, date('Y-m-d'))) {
                    $servB = new BasesService($db, $basesQ);
                    $log('bases de questões (MB): ' . json_encode($servB->medir($log)));
                    if ($config->get('questoes.rotacao_mensal', false) === true && !str_contains($feito, 'rotacao ' . date('Y-m'))) {
                        $rot = $servB->rotacionar($log, 300);
                        $log('rotação mensal: ' . json_encode($rot, JSON_UNESCAPED_UNICODE));
                        if (!$rot['falhas']) $feito .= ' rotacao ' . date('Y-m');
                    }
                    file_put_contents($marcaBases, date('Y-m-d') . ' ' . trim(preg_replace('/^\S+/', '', $feito)));
                }
            }
            // textos antigos da banca para o armazenamento, aos poucos (cada um conferido antes de marcar)
            $mig = $repo->migrarTextos($soBanca, (int)$config->get('acervo.migracao_segundos', 120), $log);
            if ($mig['migrados'] || $mig['falhas']) $log("textos para o armazenamento ($soBanca): " . json_encode($mig));
            break;
        }
        // órgão, concurso e cargos dos eventos ainda não lidos (migração 017): cargos do agregador do mesmo órgão e ano viram um concurso
        try {
            $org = (new \DizTudo\Repository\OrgaosRepository($db))->preencher(1000);
            if ($org['lidos']) $log('órgãos e concursos: ' . json_encode($org));
        } catch (\Throwable $e) {
            $log('órgãos e concursos: ' . $e->getMessage());
        }
        // com tarefa própria para Cebraspe, FCC e FGV, o processo principal só despacha (e lê os órgãos): catálogo e fila
        // dessas bancas ficam com as tarefas delas, sem trabalho em dobro
        if (!array_diff(['cebraspe', 'fgv', 'fcc'], array_values($disparar))) break;
        // Versões do catálogo: v2 trouxe os editais da Cebraspe; v3, a FGV; v4, a FCC pelo Estude Grátis.
        $versao = 'catalogo-v4';
        $atual = is_file($marca) ? (string)file_get_contents($marca) : '';
        if (!str_contains($atual, $versao) || filemtime($marca) < time() - 86400) {
            $retomar = str_contains($atual, $versao) || str_contains($atual, 'parcial');
            $r1 = $servico->sincronizarCatalogo($log, 200, $retomar);
            $r2 = $servico->sincronizarFgv($log, 200, $retomar);
            $r3 = $servico->sincronizarAgregador('fcc', $log, 150, $retomar);
            $o3 = $servico->sincronizarOficial('fcc', $log, 50, $retomar);
            $r3 = ['eventos' => $r3['eventos'] + $o3['eventos'], 'arquivos' => $r3['arquivos'] + $o3['arquivos'], 'falhas' => array_merge($r3['falhas'], $o3['falhas'])];
            $completo = !in_array('tempo esgotado', array_merge($r1['falhas'], $r2['falhas'], $r3['falhas']), true);
            file_put_contents($marca, ($completo ? $versao : 'parcial') . ' ' . date('c'));
            $log('catálogo: ' . json_encode(['cebraspe' => [$r1['eventos'], $r1['arquivos'], count($r1['falhas'])], 'fgv' => [$r2['eventos'], $r2['arquivos'], count($r2['falhas'])], 'fcc' => [$r3['eventos'], $r3['arquivos'], count($r3['falhas'])], 'completo' => $completo]));
        }
        $log('processamento: ' . json_encode($servico->processar(300, $log, 520)));
        break;
    case 'bases':    // php bin/acervo.php bases – tamanho de cada base de questões (grava no registro do central)
        $log('bases de questões (MB): ' . json_encode((new BasesService($db, $basesQ))->medir($log)));
        break;
    case 'rotacionar':   // php bin/acervo.php rotacionar – concursos fora da janela da base principal vão para a auxiliar
        $log('rotação: ' . json_encode((new BasesService($db, $basesQ))->rotacionar($log), JSON_UNESCAPED_UNICODE));
        break;
    case 'depositos':   // php bin/acervo.php depositos – registro único dos armazenamentos (migração 023); a manutenção também roda
        $o = Depositos::organizar($config, $db, $repo, __DIR__ . '/../config/armazenamentos.php', $log);
        if (!$o['registrados'] && !$o['exportados'] && !$o['falhas']) $log('depósitos: nada a fazer');
        break;
    case 'manutencao':   // disparado pelo despachante: textos antigos para o armazenamento e órgãos/concursos dos eventos novos
        $px = \DizTudo\Infra\Pdf\InstaladorPdftotext::padrao()->garantir();   // pdftotext do Xpdf em ~/bin (só se faltar)
        if ($px['situacao'] !== 'ja_instalado' && $px['situacao'] !== 'aguardando') $log('pdftotext: ' . json_encode($px, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        try {   // registro único dos armazenamentos: idempotente, só age quando há algo a registrar ou exportar
            Depositos::organizar($config, $db, $repo, __DIR__ . '/../config/armazenamentos.php', $log);
        } catch (\Throwable $e) {
            $log('depósitos: ' . $e->getMessage());
        }
        try {   // taxonomia em preparação (PD0022): sementes do repositório ainda não carregadas (uma vez cada)
            (new \DizTudo\Repository\TaxonomiaPreparacaoRepository($db))->carregarSementes(__DIR__ . '/../sementes', $log);
        } catch (\Throwable $e) {
            $log('taxonomia: ' . $e->getMessage());
        }
        $mig = $repo->migrarTextos(null, (int)$config->get('acervo.manutencao_segundos', 480), $log);
        if ($mig['migrados'] || $mig['falhas']) $log('textos para o armazenamento: ' . json_encode($mig));
        // cópias no banco dos textos já conferidos no armazenamento (autorizada pelo Diego em 06/12/2026)
        if ((bool)$config->get('acervo.limpar_textos', true)) {
            $lt = $repo->limparTextos((int)$config->get('acervo.limpeza_segundos', 180), true, $log);
            if ($lt['conferidos']) $log('limpeza dos textos: ' . json_encode($lt));
        }
        try {
            $org = (new \DizTudo\Repository\OrgaosRepository($db))->preencher(2000);
            if ($org['lidos']) $log('órgãos e concursos: ' . json_encode($org));
        } catch (\Throwable $e) {
            $log('órgãos e concursos: ' . $e->getMessage());
        }
        $backupsDados($log);
        // primeira etapa da carga das questões (sem IA): separar os cadernos, conferir e marcar separado/revisar
        if ((bool)$config->get('acervo.separar', true)) {
            try {
                $sep = $separacao()->processar($log, (int)$config->get('acervo.separacao_segundos', 300));
                if ($sep['cadernos'] || $sep['falhas']) $log('separação: ' . json_encode($sep, JSON_UNESCAPED_UNICODE));
            } catch (\Throwable $e) {
                $log('separação: ' . $e->getMessage());
            }
        }
        // expurgo: falhas definitivas das filas de PDF e de texto, com concurso, ano, banca e causa provável (migração 034)
        try {
            $db->one('select diztudo.registrar_expurgo()');
        } catch (\Throwable $e) {
            $log('expurgo: ' . $e->getMessage());
        }
        // data da prova lida sem IA no cronograma dos editais de abertura e nas retificações e remarcações (migração 046)
        if ((bool)$config->get('acervo.datas_prova', true)) {
            try {
                $dp = $datasProva()->processar($log, (int)$config->get('acervo.datas_segundos', 90));
                if ($dp['lidos'] || $dp['falhas']) $log('datas da prova: ' . json_encode($dp, JSON_UNESCAPED_UNICODE));
            } catch (\Throwable $e) {
                $log('datas da prova: ' . $e->getMessage());
            }
        }
        // estrutura dos editais de abertura com a IA (todos os cargos de uma vez), os concursos mais recentes primeiro
        if ((bool)$config->get('ia.editais_em_massa', true)) {
            try {
                $ee = $estruturaEditais()->processar($log, (int)$config->get('acervo.editais_segundos', 240));
                if ($ee['editais'] || $ee['sem_estrutura'] || $ee['falhas'] || $ee['prontas']) $log('editais: ' . json_encode($ee, JSON_UNESCAPED_UNICODE));
            } catch (\Throwable $e) {
                $log('editais: ' . $e->getMessage());
            }
        }
        break;
    case 'piloto-fgv':
        $arquivoId = $argv[2] ?? '';
        if (PHP_SAPI !== 'cli' || count($argv) !== 3 || !preg_match('/^[1-9][0-9]{0,17}$/D', $arquivoId)) {
            $log('uso: php bin/acervo.php piloto-fgv <arquivo_id>');
            exit(1);
        }
        $travaPiloto = fopen(sys_get_temp_dir() . '/diztudo_questoes.lock', 'c');
        if (!$travaPiloto || !flock($travaPiloto, LOCK_EX | LOCK_NB)) {
            $log('piloto FGV: trava de questões ocupada ou indisponível');
            exit(75);
        }
        $registroPiloto = $db->one("select id, bancas, papel, janela_anos, ano_inicio, ano_fim, situacao
            from diztudo.questoes_bases where id = 'fgv' and situacao = 'somente_leitura'");
        if (!$registroPiloto || !$basesQ->db('fgv')) {
            $log('piloto FGV: base pausada e configurada é obrigatória');
            exit(1);
        }
        // Liberação só na memória deste processo. O agendador continua lendo o registro original.
        $registroPiloto['situacao'] = 'ativa';
        $basesPiloto = new BasesQuestoes(fn() => [$registroPiloto], fn(string $id) => $basesQ->db($id));
        [$modeloPiloto, $modelo] = App::modeloClassificacao($config);
        $servicoPiloto = new ClassificacaoService(new QuestoesRepository($db, $basesPiloto), $repo, $modeloPiloto,
            (int)$config->get('ia.classificacao_diaria', 400), new ItensRepository($db, $basesPiloto), $basesPiloto, $modelo);
        $resultadoPiloto = $servicoPiloto->processar($log, 420, 1, $arquivoId);
        $log("piloto FGV $arquivoId: " . json_encode($resultadoPiloto, JSON_UNESCAPED_UNICODE));
        exit($resultadoPiloto['cadernos'] === 1 ? 0 : 1);
    case 'carregar':   // php bin/acervo.php carregar [cebraspe|fcc|outras|todas] [segundos] [max] – separa e grava nas bases, sem IA
        $grupoCarga = (string)($argv[2] ?? 'todas');
        $segCarga = max(30, min(3000, (int)($argv[3] ?? 480)));
        $maxCarga = max(1, min(5000, (int)($argv[4] ?? 400)));
        // as bases pausadas (somente_leitura, PD0021) recebem a carga só neste processo; a classificação automática segue pausada
        $basesCarga = $basesQ->liberadaParaCarga();
        $todasBancas = $basesCarga->bancasConfiguradas();
        $bancasCarga = match ($grupoCarga) {
            'cebraspe' => ['cebraspe'],
            'fcc' => ['fcc'],
            'outras' => array_values(array_diff($todasBancas, ['cebraspe', 'fcc'])),
            default => null,
        };
        $expurgoQ = new \DizTudo\Repository\ExpurgoQuestoesRepository($db);
        $servCarga = new ClassificacaoService(new QuestoesRepository($db, $basesCarga), $repo, null, 0, new ItensRepository($db, $basesCarga), $basesCarga,
            null, null, $expurgoQ);
        $inicioCarga = time();
        // recarga depois de correção do separador (migração 045): um concurso por vez, até 30% do tempo, antes da carga
        if ($grupoCarga === 'cebraspe') {
            $rRec = (new \DizTudo\Application\RecargaService($db, $repo, $basesCarga, $expurgoQ))->processar($log, max(30, intdiv($segCarga * 30, 100)), ['cebraspe']);
            if ($rRec['concursos'] || $rRec['falhas']) $log('recarga (cebraspe): ' . json_encode($rRec, JSON_UNESCAPED_UNICODE));
            try { $expurgoQ->atualizarSeparacao(); } catch (\Throwable $e) { $log('expurgo da separação: ' . $e->getMessage()); }
        }
        // primeiro a separação dos pendentes das bancas do grupo (até 35% do tempo); o que ela separa já entra na carga
        $rSep = $separacao()->processar($log, max(30, intdiv($segCarga * 35, 100)), 400, $bancasCarga ?: null);
        if ($rSep['cadernos'] || $rSep['falhas']) $log("separação ($grupoCarga): " . json_encode($rSep, JSON_UNESCAPED_UNICODE));
        $rCarga = $servCarga->carregar($log, max(30, $segCarga - (time() - $inicioCarga)), $maxCarga, $bancasCarga);
        $log("carga ($grupoCarga): " . json_encode($rCarga, JSON_UNESCAPED_UNICODE));
        // classificações prontas novas (do Claude, de hora em hora) nos cadernos já carregados, no tempo que sobrar (mínimo 60 s)
        $rProntas = $servCarga->aplicarProntas($log, max(60, $segCarga - (time() - $inicioCarga)), 200, $bancasCarga);
        if ($rProntas['cadernos'] || $rProntas['motivo'] !== 'fila vazia') $log("prontas ($grupoCarga): " . json_encode($rProntas, JSON_UNESCAPED_UNICODE));
        $marcaVazia = __DIR__ . "/../acervo_carga_vazia_$grupoCarga.txt";
        if ($rCarga['motivo'] === 'fila vazia' && $rCarga['cadernos'] === 0 && $rProntas['cadernos'] === 0 && $rSep['cadernos'] === 0) @file_put_contents($marcaVazia, date('c'));
        elseif (is_file($marcaVazia)) @unlink($marcaVazia);
        break;
    case 'reabrir-revisao':   // php bin/acervo.php reabrir-revisao – cadernos em revisão ou sem questões voltam para a separação (regras novas)
        // pacotes ZIP com texto voltam também: a separação cria uma parte por PDF. A da manutenção pega os pendentes aos poucos.
        $reab = $db->one("with up as (
            update diztudo.fila_questoes q set situacao = 'pendente', separado_em = null, atualizado_em = now()
             where q.situacao in ('revisar', 'sem_questoes')
               -- pacote ZIP sem texto (não extraído) fica; com texto, a separação cria uma parte por PDF
               and not (exists (select 1 from unnest(q.problemas) x where x like 'pacote%')
                        and not exists (select 1 from unnest(q.problemas) x where x like 'pdfs_no_pacote:%'))
            returning q.situacao) select count(*) as n from up");
        $log('reabrir-revisao: ' . (int)($reab['n'] ?? 0) . ' cadernos de volta para a separação');
        break;
    case 'reabrir-pacotes':   // php bin/acervo.php reabrir-pacotes – pacotes ZIP com texto voltam para a separação, que cria uma parte por PDF
        $reabP = $db->one("with up as (
            update diztudo.fila_questoes q set situacao = 'pendente', separado_em = null, atualizado_em = now()
             -- todos os pacotes em revisão: 230 foram marcados quando o texto ainda não era lido (hoje está no armazenamento)
             where q.situacao = 'revisar' and exists (select 1 from unnest(q.problemas) x where x like 'pacote%')
            returning 1) select count(*) as n from up");
        $log('reabrir-pacotes: ' . (int)($reabP['n'] ?? 0) . ' pacotes de volta para a separação');
        break;
    case 'avaliar-ia':   // php bin/acervo.php avaliar-ia <arquivo_id>... – compara a IA da classificação com as classificações prontas
        if (!is_array($config->get('ia.classificacao')) || empty($config->get('ia.classificacao.chave'))) {
            $log('avaliar-ia: falta o bloco ia.classificacao (provedor, modelo, chave) no config.php');
            exit(2);
        }
        $opcAval = [];
        foreach (array_slice($argv, 2) as $a) if (preg_match('/^--([a-z-]+)(?:=(.*))?$/D', $a, $m)) $opcAval[$m[1]] = $m[2] ?? true;
        $modeloForcado = isset($opcAval['modelo']) ? (string)$opcAval['modelo'] : null;
        if ($modeloForcado !== null && !in_array($modeloForcado, ['claude-haiku-5-5', 'claude-sonnet-5-5', 'claude-opus-5-5'], true)) {
            $log("avaliar-ia: modelo $modeloForcado fora da lista (Haiku, Sonnet ou Opus 5.5)");
            exit(2);
        }
        $maxForcado = isset($opcAval['max-tokens']) ? max(1000, min(32000, (int)$opcAval['max-tokens'])) : null;
        [$modeloAval, $rotuloAval] = App::modeloClassificacao($config, $modeloForcado, $maxForcado, $modeloForcado !== null || $maxForcado !== null ? 600 : null);
        $servAval = new ClassificacaoService(new QuestoesRepository($db, $basesQ), $repo, $modeloAval, 100000);
        $somaAval = ['questoes' => 0, 'disciplina' => 0, 'assunto' => 0, 'pedidos' => 0, 'tokens_entrada' => 0, 'tokens_saida' => 0];
        foreach (array_slice($argv, 2) as $idAval) {
            if (!preg_match('/^[1-9][0-9]{0,17}$/D', $idAval)) continue;
            $bancaAval = (string)($db->one('select banca from diztudo.acervo_arquivos where id = ?', [$idAval])['banca'] ?? '');
            try {
                $ra = $servAval->avaliar($idAval, $bancaAval, $log);
            } catch (\Throwable $e) {
                $log("avaliar-ia $idAval: " . $e->getMessage());
                continue;
            }
            $log("avaliar-ia $idAval ($bancaAval, $rotuloAval): " . json_encode(array_diff_key($ra, ['divergencias' => 1]), JSON_UNESCAPED_UNICODE));
            if (empty($opcAval['resumo'])) foreach ($ra['divergencias'] as $dv) $log("  diverge $dv");
            foreach ($somaAval as $k => $_) $somaAval[$k] += $ra[$k];
        }
        $pct = fn($a) => $somaAval['questoes'] ? round(100 * $a / $somaAval['questoes']) . '%' : '-';
        $log("avaliar-ia total ($rotuloAval): {$somaAval['questoes']} questões, disciplina {$pct($somaAval['disciplina'])}, assunto {$pct($somaAval['assunto'])}, "
            . "{$somaAval['pedidos']} pedidos, {$somaAval['tokens_entrada']} tokens de entrada e {$somaAval['tokens_saida']} de saída");
        exit($somaAval['questoes'] > 0 ? 0 : 1);
    case 'editais':   // php bin/acervo.php editais [n] – extrai na hora a estrutura de até n editais (padrão 3)
        $log('editais: ' . json_encode($estruturaEditais()->processar($log, 900, max(1, (int)($argv[2] ?? 3))), JSON_UNESCAPED_UNICODE));
        $log('editais (total): ' . json_encode((new \DizTudo\Repository\EditaisRepository($db))->resumo()));
        break;
    case 'datas-prova':   // php bin/acervo.php datas-prova [segundos] – lê na hora a data da prova nos editais de abertura e retificações
        $log('datas da prova: ' . json_encode($datasProva()->processar($log, max(10, (int)($argv[2] ?? 600)), 5000), JSON_UNESCAPED_UNICODE));
        break;
    case 'textos':   // php bin/acervo.php textos [bancas] [segundos] – leva os textos antigos para o armazenamento na hora
        $log('textos para o armazenamento: ' . json_encode($repo->migrarTextos(($argv[2] ?? '') ?: null, (int)($argv[3] ?? 600), $log)));
        break;
    case 'separar':   // php bin/acervo.php separar [max] [segundos] [bancas] – separa cadernos na hora (sem IA) e mostra o relatório
        $log('separação: ' . json_encode($separacao()->processar($log, (int)($argv[3] ?? 600), max(1, (int)($argv[2] ?? 400)),
            ($argv[4] ?? '') !== '' ? explode(',', (string)$argv[4]) : null), JSON_UNESCAPED_UNICODE));
        foreach ((new \DizTudo\Repository\SeparacaoRepository($db))->relatorio() as $l) $log('  ' . json_encode($l, JSON_UNESCAPED_UNICODE));
        break;
    case 'limpar-textos':   // php bin/acervo.php limpar-textos [segundos] [--aplicar] – sem --aplicar, só confere e conta
        $log('limpeza dos textos: ' . json_encode($repo->limparTextos((int)($argv[2] ?? 600), in_array('--aplicar', $argv, true), $log)));
        break;
    case 'diag-drive':   // diagnóstico da cópia para o Drive (09/12/2026): só lê; grava o estado em backup_execucoes (tarefa diag_drive)
        $raizD = __DIR__ . '/..';
        $cauda = function (string $arq, int $n = 40): array {
            if (!is_file($arq)) return ['(não existe)'];
            $ls = @file($arq, FILE_IGNORE_NEW_LINES) ?: [];
            // nada de segredo no banco: tira tokens, chaves e URLs assinadas que um erro possa ter escrito
            return array_map(fn($l) => mb_substr(preg_replace('~(Bearer\s+|access_token|refresh_token|client_secret|X-Amz-[A-Za-z]+|key|senha|password)[=:"\s]*[^\s"&,]+~i', '$1=***', $l), 0, 300),
                array_slice($ls, -$n));
        };
        $info = fn(string $arq) => is_file($arq) ? ['conteudo' => mb_substr(trim((string)file_get_contents($arq)), 0, 200), 'mtime' => date('c', (int)filemtime($arq))] : null;
        [$tD, $motD] = $travaEnvio();
        if ($tD) flock($tD, LOCK_UN);
        $diag = [
            'agora' => date('c'), 'hora_servidor' => (int)date('G'),
            'marca_carga_concluida' => $info($marcaCargaDrive),
            'backup_ativo' => $info($raizD . '/acervo_backup_ativo.txt'),
            'janela' => $info($marcaJanela),
            'geracao_trava' => $info($raizD . '/acervo_backup_geracao.txt'),
            'trava_envio' => $tD ? 'livre' : (string)$motD,
            'drive_configurado' => BackupService::gdrive($config, $raizD . '/config') !== null,
            'bancas_armazenamento' => array_keys($armazenamentos),
            'log_carga' => $cauda($raizD . '/acervo_carga_gdrive.log'),
            'log_backup' => $cauda($raizD . '/acervo_backup.log'),
            'log_disparo' => $cauda($raizD . '/acervo_disparo.log', 20),
        ];
        // segunda rodada (09/12): processos do acervo, travas em /tmp, crontab e os logs mais recentes da pasta e da home
        $ps = []; @exec('ps -eo pid=,etimes=,args= 2>/dev/null', $ps);
        $diag['processos'] = array_values(array_map(fn($l) => mb_substr(trim($l), 0, 200), array_filter($ps, fn($l) => str_contains($l, 'acervo.php'))));
        $diag['travas'] = [];
        foreach (glob(sys_get_temp_dir() . '/diztudo_*.lock') ?: [] as $f) {
            $h = @fopen($f, 'c+'); $livre = $h && flock($h, LOCK_EX | LOCK_NB); if ($h) { if ($livre) flock($h, LOCK_UN); fclose($h); }
            $diag['travas'][basename($f)] = ['mtime' => date('c', (int)filemtime($f)), 'livre' => $livre];
        }
        $ct = []; @exec('crontab -l 2>&1', $ct);
        $diag['crontab'] = array_map(fn($l) => mb_substr(preg_replace('~(token|key|senha|password|secret)[=:\s]*\S+~i', '$1=***', $l), 0, 250), $ct);
        $logs = array_merge(glob($raizD . '/*.log') ?: [], glob(dirname($raizD, 3) . '/*.log') ?: []);
        usort($logs, fn($a, $b) => filemtime($b) <=> filemtime($a));
        $diag['logs_recentes'] = [];
        foreach (array_slice($logs, 0, 8) as $f) $diag['logs_recentes'][$f] = ['mtime' => date('c', (int)filemtime($f)), 'fim' => $cauda($f, 12)];
        // terceira rodada (09/12, autorizada pelo Diego): roda uma carga curta (2 min) com os erros do PHP na saída, para ver
        // onde o processo morre
        if (in_array('--carga', $argv, true)) {
            $tmpC = tempnam(sys_get_temp_dir(), 'diag_carga');
            $codC = 0; $outC = [];
            exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr -d error_reporting=-1 -d log_errors=0 ' . escapeshellarg(__FILE__)
                . ' carga-drive 120 > ' . escapeshellarg($tmpC) . ' 2>&1', $outC, $codC);
            $diag['carga_teste'] = ['codigo_saida' => $codC, 'saida' => $cauda($tmpC, 60)];
            @unlink($tmpC);
        }
        $db->execute("insert into diztudo.backup_execucoes (tarefa, situacao, detalhe) values ('diag_drive', 'ok', ?::jsonb)",
            [json_encode($diag, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)]);
        $log('diag-drive gravado');
        break;
    case 'diag-portas':   // migração para a Oracle (10/12/2026, autorizado pelo Diego): só testa conexões de saída; grava em backup_execucoes (tarefa diag_portas)
        $alvos = [];
        foreach ([5432, 443, 80, 8443, 6543, 5433, 3306, 22, 2083] as $p) $alvos[] = ['portquiz.net', $p];   // portquiz.net atende em todas as portas
        $alvos[] = ['ep-blue-dawn-b69myc9u-pooler.c-2.sa-east-1.aws.neon.tech', 5432];   // um PostgreSQL de verdade
        $alvos[] = ['objectstorage.sa-saopaulo-1.oraclecloud.com', 443];                  // latência até a OCI São Paulo
        $res = [];
        foreach ($alvos as [$h, $p]) {
            $t0 = microtime(true); $en = 0; $es = '';
            $s = @fsockopen($h, $p, $en, $es, 6);
            $res[] = ['host' => $h, 'porta' => $p, 'abriu' => (bool)$s, 'ms' => (int)round((microtime(true) - $t0) * 1000), 'erro' => $s ? null : mb_substr("$en $es", 0, 120)];
            if ($s) fclose($s);
        }
        $ip = @file_get_contents('https://api.ipify.org', false, stream_context_create(['http' => ['timeout' => 8]]));
        $diag = ['agora' => date('c'), 'ip_saida' => $ip !== false ? trim($ip) : null, 'php' => PHP_VERSION,
            'pdo_pgsql' => extension_loaded('pdo_pgsql'), 'pgsql' => extension_loaded('pgsql'), 'ini' => php_ini_loaded_file(),
            'driver_atual' => (string)$config->get('db.driver', ''), 'conexoes' => $res];
        // segunda rodada (10/12): com o pdo_pgsql ativado no cPanel, testa uma conexão direta (só leitura) com a central
        if (extension_loaded('pdo_pgsql')) {
            try {
                $t0 = microtime(true);
                $v = (new \DizTudo\Infra\Db\PdoDatabase((string)$config->exigir('db.url')))->one('select version() as v, current_database() as d');
                $diag['pdo_central'] = ['ok' => true, 'ms' => (int)round((microtime(true) - $t0) * 1000), 'versao' => mb_substr((string)($v['v'] ?? ''), 0, 40)];
            } catch (\Throwable $e) {
                $diag['pdo_central'] = ['ok' => false, 'erro' => mb_substr(preg_replace('~(password|senha|npg_)\S*~i', '***', $e->getMessage()), 0, 200)];
            }
        }
        $db->execute("insert into diztudo.backup_execucoes (tarefa, situacao, detalhe) values ('diag_portas', 'ok', ?::jsonb)",
            [json_encode($diag, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        $log('diag-portas gravado');
        break;
    case 'carga-drive':   // carga inicial do Google Drive, uma rodada de até CARGA_SEGUNDOS (o 'trabalhar' dispara a seguinte)
        if (is_file($marcaCargaDrive)) { $log('carga do Drive: já concluída em ' . trim((string)file_get_contents($marcaCargaDrive))); break; }
        // rodada que sai sem copiar nada também vai para o histórico (no máximo uma linha por hora): sem isso, uma carga
        // bloqueada não deixava rastro no banco
        $pulada = function (string $motivo) use ($db, $log): void {
            $log("carga do Drive: $motivo; fica para a próxima");
            try {
                $db->execute("insert into diztudo.backup_execucoes (tarefa, situacao, detalhe)
                              select 'carga_gdrive', 'falhou', ?::jsonb
                               where not exists (select 1 from diztudo.backup_execucoes
                                                  where tarefa = 'carga_gdrive' and em > now() - interval '60 minutes')",
                    [json_encode(['pulada' => $motivo], JSON_UNESCAPED_UNICODE)]);
            } catch (\Throwable $e) { $log('carga do Drive: histórico não gravado: ' . $e->getMessage()); }
        };
        $gdrive = BackupService::gdrive($config, __DIR__ . '/../config');
        if ($gdrive === null) { $pulada('Drive não configurado ou sem autorização'); break; }
        [$travaB, $motivo] = $travaEnvio();
        if (!$travaB) { $pulada((string)$motivo); break; }
        $repoB = new BackupRepository($db);
        try {   // concursos de outra organizadora: pasta da organizadora ou "Outras bancas" (09/12/2026)
            $mo = (new BackupService($repoB))->moverPorOrganizadora($gdrive->comTrava(), (string)$config->get('backup_gdrive.pasta', 'DizTudo'), $log);
            if ($mo['movidos'] || $mo['reenviar']) $log('carga do Drive, pasta da organizadora: ' . json_encode($mo));
        } catch (\Throwable $e) { $log('carga do Drive, pasta da organizadora: ' . $e->getMessage()); }
        $rg = (new BackupService($repoB))->executar($gdrive->comTrava(), $armazenamentos, (string)$config->get('backup_gdrive.pasta', 'DizTudo'),
            (int)($argv[2] ?? CARGA_SEGUNDOS), $log, max(1, (int)$config->get('backup_gdrive.paralelo', 6)));
        flock($travaB, LOCK_UN);
        $resumoG = $repoB->resumo('gdrive');
        $total = ['copiados' => 0, 'pendentes' => 0, 'falhas' => 0, 'gb_copiados' => 0.0];
        foreach ($resumoG as $l) foreach ($total as $k => $_) $total[$k] += $k === 'gb_copiados' ? (float)$l[$k] : (int)$l[$k];
        $concluida = !$rg['pendentes'] && $rg['parou'] === null;
        if ($concluida) @file_put_contents($marcaCargaDrive, date('c'));
        // 'ok' = carga concluída (a tabela só aceita ok, parcial e falhou; 'concluida' era recusado e a linha se perdia)
        $situacao = $rg['parou'] !== null ? 'falhou' : ($concluida ? 'ok' : 'parcial');
        $log("carga do Drive ($situacao): " . json_encode($rg + ['total' => $total], JSON_UNESCAPED_UNICODE));
        try { $db->execute("insert into diztudo.backup_execucoes (tarefa, situacao, detalhe) values ('carga_gdrive', ?, ?::jsonb)",
            [$situacao, json_encode($rg + ['total' => $total], JSON_UNESCAPED_UNICODE)]); }
        catch (\Throwable $e) { $log('carga do Drive: histórico não gravado: ' . $e->getMessage()); }
        break;
    case 'backup':
        if (BackupService::dropbox($config, __DIR__ . '/../config') === null && BackupService::gdrive($config, __DIR__ . '/../config') === null) { $log('backup: nem Dropbox nem Drive configurados e autorizados'); break; }
        $res = $backup((int)($argv[2] ?? BACKUP_SEGUNDOS));
        if (!isset($res['trava'])) @file_put_contents($marcaJanela, $janelaBackup);   // janela concluída: não dispara de novo nesta hora
        // cada rodada fica no histórico (backup_execucoes, tarefa "pdfs"): parada, falta de autorização ou trava ocupada
        // aparecem ali, sem precisar do log do servidor
        $ruim = isset($res['trava']) || is_string($res['gdrive'] ?? null) || !empty($res['gdrive']['parou']) || !empty($res['dropbox']['parou']);
        $nada = is_array($res['gdrive'] ?? null) && !$res['gdrive']['enviados'] && !$res['gdrive']['falhas'] && !empty($res['gdrive']['pendentes']);
        try { $db->execute("insert into diztudo.backup_execucoes (tarefa, situacao, detalhe) values ('pdfs', ?, ?::jsonb)",
            [$ruim ? 'falhou' : ($nada ? 'parcial' : 'ok'), json_encode($res, JSON_UNESCAPED_UNICODE)]); }
        catch (\Throwable $e) { $log('backup: histórico não gravado: ' . $e->getMessage()); }
        $log('backup dropbox: ' . json_encode((new BackupRepository($db))->resumo('dropbox'), JSON_UNESCAPED_UNICODE));
        $log('backup gdrive: ' . json_encode((new BackupRepository($db))->resumo('gdrive'), JSON_UNESCAPED_UNICODE));
        break;
    default:
        $log('resumo: ' . json_encode($repo->resumo(), JSON_UNESCAPED_UNICODE));
}
