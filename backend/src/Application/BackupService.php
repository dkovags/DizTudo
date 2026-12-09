<?php
declare(strict_types=1);

namespace DizTudo\Application;

use DizTudo\Domain\RegrasBackup;
use DizTudo\Infra\Armazenamento\ClienteS3;
use DizTudo\Infra\Backup\ArquivoSegredo;
use DizTudo\Infra\Backup\ClienteDropbox;
use DizTudo\Infra\Backup\DestinoBackup;
use DizTudo\Infra\Backup\ErroBackup;
use DizTudo\Repository\BackupRepository;

/**
 * Copia os PDFs guardados no armazenamento (S3 de cada banca) para um destino de backup, aos poucos e com limite de
 * tempo: cada execução segue de onde a anterior parou. Configuração do Dropbox no config.php:
 *   'backup_dropbox' => ['chave_app' => '...', 'segredo_app' => '...', 'pasta' => '/DizTudo', 'segundos' => 150]
 * O refresh token vem da autorização pelo navegador e fica em config/dropbox_token.json.
 */
final class BackupService
{
    private const MAX_LOTE = 40_000_000;

    public function __construct(private readonly BackupRepository $repo)
    {
    }

    /** Cliente do Dropbox, se o app está configurado e autorizado; senão, null (backup desligado). */
    public static function dropbox(Config $config, string $pastaConfig): ?ClienteDropbox
    {
        $chave = (string)$config->get('backup_dropbox.chave_app', '');
        $segredo = (string)$config->get('backup_dropbox.segredo_app', '');
        // Dropbox desativado oficialmente em 07/12/2026 (o Drive é o backup): só volta com 'ativo' => true no config.php
        if ($chave === '' || $segredo === '' || $config->get('backup_dropbox.ativo', false) !== true) return null;
        $token = (new ArquivoSegredo(self::arquivoToken($pastaConfig)))->ler()['refresh_token'] ?? '';
        return $token !== '' ? new ClienteDropbox($chave, $segredo, (string)$token) : null;
    }

    /** Google Drive: 'backup_gdrive' => ['cliente_id' => '...', 'segredo' => '...', 'pasta' => 'DizTudo']; token em config/gdrive_token.json */
    public static function gdrive(Config $config, string $pastaConfig): ?\DizTudo\Infra\Backup\ClienteGoogleDrive
    {
        $id = (string)$config->get('backup_gdrive.cliente_id', '');
        $segredo = (string)$config->get('backup_gdrive.segredo', '');
        if ($id === '' || $segredo === '' || $config->get('backup_gdrive.ativo', true) === false) return null;
        $token = (new ArquivoSegredo(rtrim($pastaConfig, '/') . '/gdrive_token.json'))->ler()['refresh_token'] ?? '';
        return $token !== '' ? new \DizTudo\Infra\Backup\ClienteGoogleDrive($id, $segredo, (string)$token) : null;
    }

    public static function arquivoToken(string $pastaConfig): string
    {
        return rtrim($pastaConfig, '/') . '/dropbox_token.json';
    }

    /**
     * @param array<string, array<int, ClienteS3>> $armazenamentos banca → depósito → cliente
     * @return array{enviados:int,gb:float,falhas:int,parou:?string,pendentes:bool}
     */
    public function executar(DestinoBackup $destino, array $armazenamentos, string $raiz, int $segundos, callable $log, int $simultaneos = 6): array
    {
        $fim = time() + $segundos;
        $r = ['enviados' => 0, 'gb' => 0.0, 'falhas' => 0, 'parou' => null, 'pendentes' => true];
        $bytes = 0;
        $nome = $destino->nome();
        $tamanhoLote = max(6, $simultaneos * 4);
        while (time() < $fim) {
            $lote = $this->repo->pendentes($nome, $tamanhoLote, array_keys($armazenamentos));
            if (!$lote) { $r['pendentes'] = false; break; }
            // no máximo ~40 MB em memória por lote (ao menos um arquivo); o resto vem no próximo
            $soma = 0;
            foreach ($lote as $k => $a) {
                $soma += (int)($a['bytes'] ?? 0);
                if ($k > 0 && $soma > self::MAX_LOTE) { $lote = array_slice($lote, 0, $k); break; }
            }
            // caminhos do lote, com o id quando o caminho já é de outro arquivo (uma consulta só)
            $caminhos = [];
            foreach ($lote as $a) $caminhos[(string)$a['id']] = RegrasBackup::caminho($raiz, $a);
            foreach ($this->repo->caminhosOcupados($nome, $caminhos) as $id => $_) $caminhos[$id] = RegrasBackup::comId($caminhos[$id], (string)$id);
            // dois arquivos do mesmo lote com o mesmo caminho (maiúsculas e minúsculas contam igual, como no índice
            // acervo_backups_caminho): o segundo leva o id. Sem isso o registro do lote quebrava no índice único e a carga
            // morria sem gravar nada, repetindo o mesmo lote a cada rodada (09/12/2026)
            $vistos = [];
            foreach ($caminhos as $id => $c) {
                if (isset($vistos[mb_strtolower($c)])) $caminhos[$id] = $c = RegrasBackup::comId($c, (string)$id);
                $vistos[mb_strtolower($c)] = true;
            }
            // leitura em paralelo, por depósito
            $porDeposito = [];
            $conteudo = [];
            foreach ($lote as $a) {
                $id = (string)$a['id'];
                $dono = $a['banca_deposito'] ?? strstr((string)$a['objeto'], '/', true);   // o documento está no armazenamento da banca que o guardou
                $s3 = $armazenamentos[is_string($dono) && isset($armazenamentos[$dono]) ? $dono : $a['banca']][(int)($a['deposito'] ?? 1)] ?? null;
                if ($s3 === null) { $this->falhou($destino, $id, $caminhos[$id], 'depósito ' . ($a['deposito'] ?? 1) . ' da banca não configurado', $log, $r); continue; }
                $porDeposito[spl_object_id($s3)]['s3'] = $s3;
                $porDeposito[spl_object_id($s3)]['itens'][$id] = (string)$a['objeto'];
            }
            foreach ($porDeposito as $d) {
                $lidos = method_exists($d['s3'], 'lerVarios') ? $d['s3']->lerVarios(array_values($d['itens']), $simultaneos)
                    : array_combine(array_values($d['itens']), array_map(function ($o) use ($d) { try { return $d['s3']->ler($o); } catch (\RuntimeException $e) { return $e; } }, array_values($d['itens'])));
                foreach ($d['itens'] as $id => $objeto) {
                    $x = $lidos[$objeto] ?? new \RuntimeException('não lido');
                    if ($x instanceof \Throwable) $this->falhou($destino, (string)$id, $caminhos[$id], $x->getMessage(), $log, $r);
                    else $conteudo[(string)$id] = $x;
                }
            }
            if (!$conteudo) continue;
            // envio em lote
            $porCaminho = [];
            foreach ($conteudo as $id => $c) $porCaminho[$caminhos[$id]] = $c;
            try {
                $res = $destino->enviarVarios($porCaminho, $simultaneos);
            } catch (ErroBackup $e) {
                if ($e->parar) { $r['parou'] = $e->getMessage(); $log("backup $nome interrompido: " . $e->getMessage()); break; }
                $res = array_fill_keys(array_keys($porCaminho), $e->getMessage());
            }
            $ok = [];
            foreach ($conteudo as $id => $c) {
                $erro = array_key_exists($caminhos[$id], $res) ? $res[$caminhos[$id]] : 'sem resposta';   // null = enviado
                if ($erro === null) {
                    $ok[] = [(string)$id, $caminhos[$id], strlen($c), md5($c), method_exists($destino, 'travado') && $destino->travado($caminhos[$id])];
                    $bytes += strlen($c);
                }
                else $this->falhou($destino, (string)$id, $caminhos[$id], $erro, $log, $r);
            }
            $this->repo->registrarEnvios($nome, $ok);
            $r['enviados'] += count($ok);
            unset($conteudo, $porCaminho);
        }
        $r['gb'] = round($bytes / 1e9, 3);
        return $r;
    }

    /**
     * Confere as cópias no Google Drive contra o registro: a que falta, tem outro tamanho ou outro MD5 volta para a fila
     * (é copiada de novo na mesma janela); a íntegra é travada contra edição se ainda não estiver. Nas cópias antigas,
     * sem MD5 registrado, o MD5 vem do original no armazenamento, aos poucos (limite por rodada).
     * @param array<string, array<int, ClienteS3>> $armazenamentos
     * @return array{no_drive:int, registradas:int, integras:int, ausentes:int, alteradas:int, md5_conferidos:int, travadas:int, falhas_trava:int, restam:bool}
     */
    public function conferirDrive(\DizTudo\Infra\Backup\ClienteGoogleDrive $drive, array $armazenamentos, string $raiz, int $segundos, callable $log, int $simultaneos = 6, int $maxMd5 = 3000): array
    {
        $fim = time() + max(60, $segundos);
        $inv = $drive->inventario($raiz);
        $copias = $this->repo->copiasFeitas($drive->nome());
        $r = ['no_drive' => count($inv), 'registradas' => count($copias), 'integras' => 0, 'ausentes' => 0, 'alteradas' => 0, 'md5_conferidos' => 0,
            'travadas' => 0, 'falhas_trava' => 0, 'restam' => false];
        ['recopiar' => $recopiar, 'ok' => $ok, 'sem_md5' => $semMd5, 'travar' => $travar] = RegrasBackup::conferir($copias, $inv);
        $r['ausentes'] = count(array_filter($recopiar, fn($m) => $m === 'ausente no Drive'));
        $r['alteradas'] = count($recopiar) - $r['ausentes'];
        // cópias antigas: MD5 do original (no armazenamento) contra o do Drive
        $fila = array_slice($semMd5, 0, $maxMd5, true);
        $r['restam'] = count($semMd5) > count($fila);
        foreach (array_chunk($fila, max(6, $simultaneos * 4), true) as $lote) {
            if (time() >= $fim) { $r['restam'] = true; break; }
            $porDeposito = [];
            foreach ($lote as $id => [$c]) {
                $dono = $c['banca_deposito'] ?? strstr((string)$c['objeto'], '/', true);
                $s3 = $armazenamentos[is_string($dono) && isset($armazenamentos[$dono]) ? $dono : $c['banca']][(int)($c['deposito'] ?? 1)] ?? null;
                if ($s3 === null || empty($c['objeto'])) continue;
                $porDeposito[spl_object_id($s3)]['s3'] = $s3;
                $porDeposito[spl_object_id($s3)]['itens'][$id] = (string)$c['objeto'];
            }
            foreach ($porDeposito as $d) {
                $lidos = $d['s3']->lerVarios(array_values($d['itens']), $simultaneos);
                foreach ($d['itens'] as $id => $objeto) {
                    $x = $lidos[$objeto] ?? null;
                    if (!is_string($x)) continue;   // original ilegível agora: fica para a próxima
                    $m = md5($x);
                    [$c, $md5Drive] = $lote[$id];
                    if ($md5Drive !== null && $md5Drive !== $m) { $recopiar[(string)$id] = 'conteúdo diferente do original'; $r['alteradas']++; continue; }
                    $r['md5_conferidos']++;
                    $f = $inv[(string)$c['caminho']];
                    $ok[(string)$id] = ['md5' => $m, 'bloqueado' => $f['travado']];
                    if (!$f['travado']) $travar[$f['id']] = (string)$id;
                }
            }
        }
        if ($recopiar) { $this->repo->recopiar($drive->nome(), $recopiar); $log('conferência do Drive: ' . count($recopiar) . ' cópia(s) voltam para a fila'); }
        // trava as íntegras que ainda não estão travadas (quanto der no tempo)
        foreach (array_chunk($travar, 60, true) as $lote) {
            if (time() >= $fim) { $r['restam'] = true; break; }
            foreach ($drive->travarVarios(array_map('strval', array_keys($lote)), $simultaneos) as $idDrive => $erro) {
                $aid = $lote[$idDrive] ?? null;
                if ($aid === null) continue;
                if ($erro === null) { $ok[$aid]['bloqueado'] = true; $r['travadas']++; } else $r['falhas_trava']++;
            }
        }
        $this->repo->conferidas($drive->nome(), $ok);
        $r['integras'] = count($ok);
        return $r;
    }

    /**
     * Move para o lugar da regra atual as cópias feitas com a regra anterior (antes das subpastas Provas e Gabaritos).
     * @return array{movidos:int, reenviar:int, restam:bool}
     */
    public function reorganizar(DestinoBackup $destino, string $raiz, int $segundos, callable $log): array
    {
        $fim = time() + $segundos;
        $r = ['movidos' => 0, 'reenviar' => 0, 'restam' => true];
        while (time() < $fim) {
            $lote = $this->repo->foraDaRegra($destino->nome(), 100);
            if (!$lote) { $r['restam'] = false; break; }
            foreach ($lote as $a) {
                if (time() >= $fim) break 2;
                $id = (string)$a['id'];
                $de = (string)$a['caminho'];
                $para = RegrasBackup::caminho($raiz, $a);
                if (str_contains(basename($de), " [$id]")) $para = RegrasBackup::comId($para, $id);   // mantém o id de uma colisão
                elseif ($this->repo->caminhoOcupado($destino->nome(), $para, $id)) $para = RegrasBackup::comId($para, $id);
                try {
                    if ($destino->mover($de, $para)) { $this->repo->atualizarCaminho($id, $destino->nome(), $para); $r['movidos']++; }
                    else { $this->repo->esquecer($id, $destino->nome()); $r['reenviar']++; }
                } catch (ErroBackup $e) {
                    $log("backup {$destino->nome()}: não moveu o arquivo $id: " . $e->getMessage());
                    if ($e->parar) break 2;
                    $this->repo->esquecer($id, $destino->nome());   // não move: envia de novo no lugar certo
                    $r['reenviar']++;
                }
            }
        }
        return $r;
    }

    /**
     * Leva para a pasta da organizadora (ou "Outras bancas") as cópias de concursos que a banca do acervo só publicou.
     * São poucos (organizadora gravada à mão); cópias já no lugar ficam como estão.
     * @return array{movidos:int, reenviar:int}
     */
    public function moverPorOrganizadora(DestinoBackup $destino, string $raiz, callable $log): array
    {
        $r = ['movidos' => 0, 'reenviar' => 0];
        foreach ($this->repo->comOrganizadora($destino->nome()) as $a) {
            $id = (string)$a['id'];
            $de = (string)$a['caminho'];
            $para = RegrasBackup::caminho($raiz, $a);
            if (str_contains(basename($de), " [$id]")) $para = RegrasBackup::comId($para, $id);
            if (mb_strtolower($para) === mb_strtolower($de)) continue;
            if ($this->repo->caminhoOcupado($destino->nome(), $para, $id)) $para = RegrasBackup::comId($para, $id);
            try {
                if ($destino->mover($de, $para)) { $this->repo->atualizarCaminho($id, $destino->nome(), $para); $r['movidos']++; }
                else { $this->repo->esquecer($id, $destino->nome()); $r['reenviar']++; }
            } catch (ErroBackup $e) {
                $log("backup {$destino->nome()}: não moveu o arquivo $id para a pasta da organizadora: " . $e->getMessage());
                if ($e->parar) break;
                $this->repo->esquecer($id, $destino->nome());
                $r['reenviar']++;
            }
        }
        return $r;
    }

    private function falhou(DestinoBackup $destino, string $id, string $caminho, string $erro, callable $log, array &$r): void
    {
        $this->repo->registrarFalha($id, $destino->nome(), $caminho, $erro);
        $r['falhas']++;
        $log("backup {$destino->nome()}: falha no arquivo $id: $erro");
    }
}
