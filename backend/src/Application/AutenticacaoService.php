<?php
declare(strict_types=1);

namespace DizTudo\Application;

use DizTudo\Http\HttpException;
use DizTudo\Infra\Google\GoogleOAuth;
use DizTudo\Repository\SessaoRepository;
use DizTudo\Repository\UsuarioRepository;

/**
 * Login Google, sessões e quem tem acesso: o dono (app.dono_email) e os e-mails de diztudo.autorizados.
 * A sessão é um token aleatório num cookie HttpOnly; no banco fica só o sha256 dele.
 */
final class AutenticacaoService
{
    public function __construct(
        private readonly Config $config,
        private readonly ?GoogleOAuth $google,
        private readonly UsuarioRepository $usuarios,
        private readonly SessaoRepository $sessoes,
    ) {
    }

    private static function aleatorio(int $bytes = 32): string
    {
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }

    /** Endereço de volta permitido (uma das origens do app); senão, a página inicial do app. */
    public function voltaSegura(?string $volta): string
    {
        $padrao = (string)$this->config->exigir('app.url_frontend');
        if (!$volta) return $padrao;
        foreach ((array)$this->config->get('app.origens', []) as $o) {
            if ($volta === $o || str_starts_with($volta, rtrim($o, '/') . '/')) return $volta;
        }
        return $padrao;
    }

    public function iniciarLogin(?string $volta): string
    {
        if (!$this->google) throw new HttpException(503, 'Login Google não configurado.');
        $estado = self::aleatorio();
        $verificador = self::aleatorio(48);
        $this->sessoes->guardarEstadoOAuth(hash('sha256', $estado), $verificador, $this->voltaSegura($volta));
        return $this->google->urlDeLogin($estado, $verificador);
    }

    /** @return array{token:?string, volta:string, erro:?string} */
    public function concluirLogin(string $codigo, string $estado, ?string $ip, ?string $agente): array
    {
        $e = $this->sessoes->consumirEstadoOAuth(hash('sha256', $estado));
        if (!$e) return ['token' => null, 'volta' => $this->voltaSegura(null), 'erro' => 'login-expirado'];
        try {
            $g = $this->google->trocarCodigo($codigo, $e['verificador']);
        } catch (\RuntimeException) {
            return ['token' => null, 'volta' => $e['volta'], 'erro' => 'login-falhou'];
        }
        $email = strtolower(trim((string)$g['email']));
        if (!$this->temAcesso($email)) return ['token' => null, 'volta' => $e['volta'], 'erro' => 'nao-autorizado:' . $email];
        $uid = $this->usuarios->registrarLogin($email, $g['nome'], $g['foto'], $g['sub']);
        return ['token' => $this->abrirSessao($uid, $ip, $agente, $g['id_token'] ?? null), 'volta' => $e['volta'], 'erro' => null];
    }

    /** Só em app.ambiente = dev: entra com um e-mail autorizado, sem Google (testes locais). */
    public function loginDev(string $email, ?string $ip): string
    {
        if (!$this->config->dev()) throw HttpException::naoEncontrado();
        $email = strtolower(trim($email));
        if (!$this->temAcesso($email)) throw HttpException::proibido('E-mail sem acesso.');
        return $this->abrirSessao($this->usuarios->registrarLogin($email, null, null, null), $ip, 'dev');
    }

    private function abrirSessao(string $usuarioId, ?string $ip, ?string $agente, ?string $tokenRegistro = null): string
    {
        $token = self::aleatorio();
        $this->sessoes->criar(hash('sha256', $token), $usuarioId, (int)$this->config->get('sessao.dias', 30), $ip, $agente, $tokenRegistro);
        return $token;
    }

    /** ID token do Google do login, para o registro de acessos do portal. Uso único. */
    public function tokenRegistro(?string $token): ?string
    {
        return $token ? $this->sessoes->consumirTokenRegistro(hash('sha256', $token)) : null;
    }

    private function dono(): string
    {
        return strtolower((string)$this->config->exigir('app.dono_email'));
    }

    private function temAcesso(string $email): bool
    {
        return $email === $this->dono() || $this->usuarios->autorizado($email);
    }

    /** Contexto da requisição a partir do token do cookie; null se não houver sessão válida (ou o acesso foi retirado). */
    public function contexto(?string $token): ?Contexto
    {
        if (!$token) return null;
        $u = $this->sessoes->usuarioDaSessao(hash('sha256', $token));
        if (!$u) return null;
        $email = strtolower($u['email']);
        if (!$this->temAcesso($email)) return null;
        return new Contexto($u['id'], $email, $u['nome'], $email === $this->dono());
    }

    public function renovarSessao(?string $token): bool
    {
        return $token ? $this->sessoes->renovar(hash('sha256', $token), (int)$this->config->get('sessao.dias', 30)) : false;
    }

    public function sair(?string $token): void
    {
        if ($token) $this->sessoes->apagar(hash('sha256', $token));
    }
}
