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
    public function __construct(private readonly BackupRepository $repo)
    {
    }

    /** Cliente do Dropbox, se o app está configurado e autorizado; senão, null (backup desligado). */
    public static function dropbox(Config $config, string $pastaConfig): ?ClienteDropbox
    {
        $chave = (string)$config->get('backup_dropbox.chave_app', '');
        $segredo = (string)$config->get('backup_dropbox.segredo_app', '');
        if ($chave === '' || $segredo === '' || $config->get('backup_dropbox.ativo', true) === false) return null;
        $token = (new ArquivoSegredo(self::arquivoToken($pastaConfig)))->ler()['refresh_token'] ?? '';
        return $token !== '' ? new ClienteDropbox($chave, $segredo, (string)$token) : null;
    }

    public static function arquivoToken(string $pastaConfig): string
    {
        return rtrim($pastaConfig, '/') . '/dropbox_token.json';
    }

    /**
     * @param array<string, array<int, ClienteS3>> $armazenamentos banca → depósito → cliente
     * @return array{enviados:int,gb:float,falhas:int,parou:?string,pendentes:bool}
     */
    public function executar(DestinoBackup $destino, array $armazenamentos, string $raiz, int $segundos, callable $log): array
    {
        $fim = time() + $segundos;
        $r = ['enviados' => 0, 'gb' => 0.0, 'falhas' => 0, 'parou' => null, 'pendentes' => true];
        $bytes = 0;
        while (time() < $fim) {
            $lote = $this->repo->pendentes($destino->nome(), 40, array_keys($armazenamentos));
            if (!$lote) { $r['pendentes'] = false; break; }
            foreach ($lote as $a) {
                if (time() >= $fim) break 2;
                $id = (string)$a['id'];
                $caminho = RegrasBackup::caminho($raiz, $a);
                if ($this->repo->caminhoOcupado($destino->nome(), $caminho, $id)) $caminho = RegrasBackup::comId($caminho, $id);
                $s3 = $armazenamentos[$a['banca']][(int)($a['deposito'] ?? 1)] ?? null;
                try {
                    if ($s3 === null) throw new ErroBackup('depósito ' . ($a['deposito'] ?? 1) . ' da banca não configurado');
                    $corpo = $s3->ler((string)$a['objeto']);
                    $destino->enviar($caminho, $corpo);
                    $this->repo->registrarEnvio($id, $destino->nome(), $caminho, strlen($corpo));
                    $r['enviados']++;
                    $bytes += strlen($corpo);
                } catch (ErroBackup $e) {
                    if ($e->parar) { $r['parou'] = $e->getMessage(); $log('backup ' . $destino->nome() . ' interrompido: ' . $e->getMessage()); break 2; }
                    $this->falhou($destino, $id, $caminho, $e->getMessage(), $log, $r);
                } catch (\RuntimeException $e) {
                    $this->falhou($destino, $id, $caminho, $e->getMessage(), $log, $r);
                }
            }
        }
        $r['gb'] = round($bytes / 1e9, 3);
        return $r;
    }

    private function falhou(DestinoBackup $destino, string $id, string $caminho, string $erro, callable $log, array &$r): void
    {
        $this->repo->registrarFalha($id, $destino->nome(), $caminho, $erro);
        $r['falhas']++;
        $log("backup {$destino->nome()}: falha no arquivo $id: $erro");
    }
}
