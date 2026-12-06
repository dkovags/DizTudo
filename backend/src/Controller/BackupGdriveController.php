<?php
declare(strict_types=1);

namespace DizTudo\Controller;

use DizTudo\Application\BackupService;
use DizTudo\Application\Config;
use DizTudo\Application\Contexto;
use DizTudo\Http\HttpException;
use DizTudo\Http\Request;
use DizTudo\Http\Response;
use DizTudo\Infra\Backup\ArquivoSegredo;
use DizTudo\Infra\Backup\ClienteGoogleDrive;
use DizTudo\Repository\BackupRepository;

/**
 * Backup no Google Drive (o oficial), só para o dono:
 *   GET /backup/gdrive/autorizar  → tela do Google (uma vez; o refresh token fica em config/gdrive_token.json)
 *   GET /backup/gdrive/retorno    → volta do Google com o código
 *   GET /backup/gdrive            → situação do envio por banca
 */
final class BackupGdriveController
{
    public function __construct(private readonly Config $config, private readonly string $pastaConfig, private readonly BackupRepository $repo)
    {
    }

    public function autorizar(Request $r, Contexto $c): Response
    {
        $this->soDono($c);
        $estado = bin2hex(random_bytes(16));
        $this->estado()->gravar(['estado' => $estado, 'expira' => time() + 900]);
        return Response::redirecionar(ClienteGoogleDrive::urlAutorizacao((string)$this->config->exigir('backup_gdrive.cliente_id'), $this->retornoUrl(), $estado));
    }

    public function retorno(Request $r, Contexto $c): Response
    {
        $this->soDono($c);
        $salvo = $this->estado()->ler();
        $this->estado()->apagar();
        if (isset($r->query['error'])) return $this->pagina('Autorização cancelada no Google. Nada foi alterado.');
        $estado = (string)($r->query['state'] ?? '');
        if (!$salvo || ($salvo['expira'] ?? 0) < time() || !hash_equals((string)($salvo['estado'] ?? ''), $estado) || empty($r->query['code'])) {
            return $this->pagina('O pedido de autorização venceu ou não confere. Abra de novo o endereço de autorização.', 400);
        }
        $token = ClienteGoogleDrive::trocarCodigo((string)$this->config->exigir('backup_gdrive.cliente_id'), (string)$this->config->exigir('backup_gdrive.segredo'),
            (string)$r->query['code'], $this->retornoUrl());
        (new ArquivoSegredo(rtrim($this->pastaConfig, '/') . '/gdrive_token.json'))->gravar(['refresh_token' => $token, 'autorizado_em' => date('c')]);
        return $this->pagina('Google Drive conectado. Os backups começam na próxima execução das tarefas do acervo.');
    }

    public function situacao(Request $r, Contexto $c): Response
    {
        $this->soDono($c);
        return Response::json([
            'autorizado' => BackupService::gdrive($this->config, $this->pastaConfig) !== null,
            'pasta' => (string)$this->config->get('backup_gdrive.pasta', 'DizTudo'),
            'bancas' => $this->repo->resumo('gdrive'),
        ]);
    }

    /**
     * GET /backup/gdrive/chaves – gera o par de chaves do backup cifrado do config.php: guarda a pública em
     * config/backup_chave_publica.txt e mostra a privada uma única vez (não fica gravada em lugar nenhum).
     * Com uma chave já existente, só gera outra com ?nova=1.
     */
    public function chaves(Request $r, Contexto $c): Response
    {
        $this->soDono($c);
        $arq = self::arquivoChavePublica($this->pastaConfig);
        $existe = (string)$this->config->get('backup_gdrive.chave_publica', '') !== '' || is_file($arq);
        if ($existe && ($r->query['nova'] ?? '') !== '1') {
            return $this->pagina('Já existe uma chave pública para o backup do config.php. Para trocar (as cópias antigas continuam abrindo só com a chave privada antiga), abra este endereço com ?nova=1 no fim.');
        }
        $k = \DizTudo\Application\BackupDadosService::gerarChaves();
        if (@file_put_contents($arq, $k['publica']) === false) return $this->pagina('Não foi possível gravar a chave pública no servidor.', 500);
        @chmod($arq, 0600);
        $resp = new Response(200, '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width">'
            . '<title>DizTudo – chave do backup</title><div style="font:16px system-ui;margin:1.5rem;max-width:40rem">'
            . '<p><b>Chave privada do backup do config.php.</b> Ela aparece só agora: copie, imprima ou passe para um pen drive. '
            . 'Sem ela as cópias cifradas não abrem. Não guarde no Drive nem no e-mail.</p>'
            . '<p style="word-break:break-all;font:15px ui-monospace,monospace;background:#f3f3f3;padding:1rem;border-radius:8px;user-select:all">'
            . htmlspecialchars($k['privada']) . '</p>'
            . '<p>A chave pública já foi guardada no servidor; não precisa mexer no config.php.</p></div>');
        $resp->cabecalhos['Content-Type'] = 'text/html; charset=utf-8';
        $resp->cabecalhos['Cache-Control'] = 'no-store';
        return $resp;
    }

    public static function arquivoChavePublica(string $pastaConfig): string
    {
        return rtrim($pastaConfig, '/') . '/backup_chave_publica.txt';
    }

    private function soDono(Contexto $c): void
    {
        if (!$c->admin) throw HttpException::proibido('Só o dono do DizTudo configura o backup.');
    }

    /** Endereço de retorno cadastrado no cliente OAuth do Google Cloud. */
    private function retornoUrl(): string
    {
        $base = (string)$this->config->get('backup_gdrive.retorno', '');
        if ($base !== '') return $base;
        $g = parse_url((string)$this->config->get('google.redirect_uri', 'https://kovags.com'));
        return ($g['scheme'] ?? 'https') . '://' . ($g['host'] ?? 'kovags.com') . rtrim((string)$this->config->get('app.base_path', ''), '/')
            . '/backup/gdrive/retorno';
    }

    private function estado(): ArquivoSegredo
    {
        return new ArquivoSegredo(rtrim($this->pastaConfig, '/') . '/gdrive_estado.json');
    }

    private function pagina(string $texto, int $status = 200): Response
    {
        $resp = new Response($status, '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width">'
            . '<title>DizTudo – backup</title><p style="font:16px system-ui;margin:2rem">' . htmlspecialchars($texto) . '</p>');
        $resp->cabecalhos['Content-Type'] = 'text/html; charset=utf-8';
        return $resp;
    }
}
