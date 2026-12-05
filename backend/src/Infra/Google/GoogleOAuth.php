<?php
declare(strict_types=1);

namespace DizTudo\Infra\Google;

/**
 * Login com Google (OpenID Connect, fluxo "authorization code" com PKCE), feito no servidor.
 * O id_token vem direto do endpoint de token do Google por TLS, então basta conferir emissor,
 * audiência, validade e e-mail verificado (OpenID Connect Core, seção 3.1.3.7).
 */
final class GoogleOAuth
{
    private const AUTH = 'https://accounts.google.com/o/oauth2/v2/auth';
    private const TOKEN = 'https://oauth2.googleapis.com/token';

    public function __construct(
        private readonly string $clientId,
        private readonly string $clientSecret,
        private readonly string $redirectUri,
    ) {
    }

    public function urlDeLogin(string $estado, string $verificador): string
    {
        $desafio = rtrim(strtr(base64_encode(hash('sha256', $verificador, true)), '+/', '-_'), '=');
        return self::AUTH . '?' . http_build_query([
            'client_id' => $this->clientId,
            'redirect_uri' => $this->redirectUri,
            'response_type' => 'code',
            'scope' => 'openid email profile',
            'state' => $estado,
            'code_challenge' => $desafio,
            'code_challenge_method' => 'S256',
            'prompt' => 'select_account',
        ]);
    }

    /** @return array{email:string,nome:?string,foto:?string,sub:string,id_token:string} */
    public function trocarCodigo(string $codigo, string $verificador): array
    {
        $ch = curl_init(self::TOKEN);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_POSTFIELDS => http_build_query([
                'code' => $codigo,
                'client_id' => $this->clientId,
                'client_secret' => $this->clientSecret,
                'redirect_uri' => $this->redirectUri,
                'grant_type' => 'authorization_code',
                'code_verifier' => $verificador,
            ]),
        ]);
        $resp = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $j = is_string($resp) ? json_decode($resp, true) : null;
        if ($status !== 200 || !is_array($j) || empty($j['id_token'])) throw new \RuntimeException('Google recusou o código de login.');
        $partes = explode('.', $j['id_token']);
        if (count($partes) !== 3) throw new \RuntimeException('id_token inválido.');
        $c = json_decode(base64_decode(strtr($partes[1], '-_', '+/')), true);
        if (!is_array($c)) throw new \RuntimeException('id_token inválido.');
        if (!in_array($c['iss'] ?? '', ['accounts.google.com', 'https://accounts.google.com'], true)) throw new \RuntimeException('Emissor inválido.');
        if (($c['aud'] ?? '') !== $this->clientId) throw new \RuntimeException('Audiência inválida.');
        if (($c['exp'] ?? 0) < time()) throw new \RuntimeException('id_token expirado.');
        if (empty($c['email']) || ($c['email_verified'] ?? false) !== true) throw new \RuntimeException('E-mail do Google não verificado.');
        return ['email' => strtolower($c['email']), 'nome' => $c['name'] ?? null, 'foto' => $c['picture'] ?? null, 'sub' => (string)$c['sub'],
            'id_token' => (string)$j['id_token']];
    }
}
