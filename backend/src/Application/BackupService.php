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
                if ($erro === null) { $ok[] = [(string)$id, $caminhos[$id], strlen($c)]; $bytes += strlen($c); }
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

    private function falhou(DestinoBackup $destino, string $id, string $caminho, string $erro, callable $log, array &$r): void
    {
        $this->repo->registrarFalha($id, $destino->nome(), $caminho, $erro);
        $r['falhas']++;
        $log("backup {$destino->nome()}: falha no arquivo $id: $erro");
    }
}
