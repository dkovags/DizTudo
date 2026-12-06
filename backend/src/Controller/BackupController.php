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
use DizTudo\Infra\Backup\ClienteDropbox;
use DizTudo\Repository\BackupRepository;

/**
 * Backup dos PDFs no Dropbox, só para o dono:
 *   GET /backup/dropbox/autorizar  → tela do Dropbox (uma vez; o refresh token fica em config/dropbox_token.json)
 *   GET /backup/dropbox/retorno    → volta do Dropbox com o código
 *   GET /backup/dropbox            → situação do envio por banca
 */
final class BackupController
{
    public function __construct(
        private readonly Config $config,
        private readonly string $pastaConfig,
        private readonly BackupRepository $repo,
    ) {
    }

    public function autorizar(Request $r, Contexto $c): Response
    {
        $this->soDono($c);
        $estado = bin2hex(random_bytes(16));
        $this->estado()->gravar(['estado' => $estado, 'expira' => time() + 900]);
        return Response::redirecionar(ClienteDropbox::urlAutorizacao($this->chave(), $this->retornoUrl(), $estado));
    }

    public function retorno(Request $r, Contexto $c): Response
    {
        $this->soDono($c);
        $salvo = $this->estado()->ler();
        $this->estado()->apagar();
        if (isset($r->query['error'])) return $this->pagina('Autorização cancelada no Dropbox. Nada foi alterado.');
        $estado = (string)($r->query['state'] ?? '');
        if (!$salvo || ($salvo['expira'] ?? 0) < time() || !hash_equals((string)($salvo['estado'] ?? ''), $estado) || empty($r->query['code'])) {
            return $this->pagina('O pedido de autorização venceu ou não confere. Abra de novo o endereço de autorização.', 400);
        }
        $token = ClienteDropbox::trocarCodigo($this->chave(), (string)$this->config->exigir('backup_dropbox.segredo_app'),
            (string)$r->query['code'], $this->retornoUrl());
        (new ArquivoSegredo(BackupService::arquivoToken($this->pastaConfig)))->gravar(['refresh_token' => $token, 'autorizado_em' => date('c')]);
        return $this->pagina('Dropbox conectado. O envio dos PDFs começa na próxima execução das tarefas do acervo.');
    }

    public function situacao(Request $r, Contexto $c): Response
    {
        $this->soDono($c);
        return Response::json([
            'autorizado' => BackupService::dropbox($this->config, $this->pastaConfig) !== null,
            'pasta' => (string)$this->config->get('backup_dropbox.pasta', '/DizTudo'),
            'bancas' => $this->repo->resumo('dropbox'),
        ]);
    }

    private function soDono(Contexto $c): void
    {
        if (!$c->admin) throw HttpException::proibido('Só o dono do DizTudo configura o backup.');
    }

    private function chave(): string
    {
        return (string)$this->config->exigir('backup_dropbox.chave_app');
    }

    /** Endereço de retorno cadastrado no app do Dropbox: mesmo domínio do login do Google, mais o caminho da API. */
    private function retornoUrl(): string
    {
        $base = (string)$this->config->get('backup_dropbox.retorno', '');
        if ($base !== '') return $base;
        $g = parse_url((string)$this->config->get('google.redirect_uri', 'https://kovags.com'));
        return ($g['scheme'] ?? 'https') . '://' . ($g['host'] ?? 'kovags.com') . rtrim((string)$this->config->get('app.base_path', ''), '/')
            . '/backup/dropbox/retorno';
    }

    private function estado(): ArquivoSegredo
    {
        return new ArquivoSegredo(rtrim($this->pastaConfig, '/') . '/dropbox_estado.json');
    }

    private function pagina(string $texto, int $status = 200): Response
    {
        $resp = new Response($status, '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width">'
            . '<title>DizTudo – backup</title><p style="font:16px system-ui;margin:2rem">' . htmlspecialchars($texto) . '</p>');
        $resp->cabecalhos['Content-Type'] = 'text/html; charset=utf-8';
        return $resp;
    }
}
