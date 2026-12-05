<?php
declare(strict_types=1);

namespace DizTudo\Controller;

use DizTudo\Application\AutenticacaoService;
use DizTudo\Application\Contexto;
use DizTudo\Http\Cookies;
use DizTudo\Http\Request;
use DizTudo\Http\Response;

final class AuthController
{
    public function __construct(
        private readonly AutenticacaoService $auth,
        private readonly Cookies $cookies,
        private readonly bool $iaDisponivel = false,
    ) {
    }

    /** GET /auth/google?volta=… → tela do Google */
    public function google(Request $r): Response
    {
        return Response::redirecionar($this->auth->iniciarLogin($r->query['volta'] ?? null));
    }

    /** GET /auth/google/retorno?code&state → cria a sessão e volta para o app */
    public function retorno(Request $r): Response
    {
        if (isset($r->query['error']) || empty($r->query['code']) || empty($r->query['state'])) {
            return Response::redirecionar($this->comErro($this->auth->voltaSegura(null), 'login-cancelado'));
        }
        $x = $this->auth->concluirLogin((string)$r->query['code'], (string)$r->query['state'], $r->ip, $r->cabecalho('user-agent'));
        if (!$x['token']) return Response::redirecionar($this->comErro($x['volta'], (string)$x['erro']));
        $resp = Response::redirecionar($x['volta']);
        $resp->cookies[] = $this->cookies->sessao($x['token']);
        return $resp;
    }

    /** POST /auth/dev {email} – só em ambiente dev */
    public function dev(Request $r): Response
    {
        $token = $this->auth->loginDev((string)($r->documento()['email'] ?? ''), $r->ip);
        $resp = Response::json(['ok' => true]);
        $resp->cookies[] = $this->cookies->sessao($token);
        return $resp;
    }

    /** POST /auth/sair */
    public function sair(Request $r): Response
    {
        $this->auth->sair($this->cookies->ler($r));
        $resp = Response::vazio();
        $resp->cookies[] = $this->cookies->apagar();
        return $resp;
    }

    /** GET /auth/registro → {token}: ID token do login para o registro de acessos do portal (uma vez por sessão) */
    public function registro(Request $r, Contexto $c): Response
    {
        return Response::json(['token' => $this->auth->tokenRegistro($this->cookies->ler($r))]);
    }

    /** GET /eu → quem entrou e se a IA está ligada no servidor */
    public function eu(Request $r, Contexto $c): Response
    {
        return Response::json($c->paraApi() + ['ia' => $this->iaDisponivel]);
    }

    private function comErro(string $volta, string $erro): string
    {
        $frag = '';
        if (($p = strpos($volta, '#')) !== false) {
            $frag = substr($volta, $p);
            $volta = substr($volta, 0, $p);
        }
        return $volta . (str_contains($volta, '?') ? '&' : '?') . 'login_erro=' . rawurlencode($erro) . $frag;
    }
}
