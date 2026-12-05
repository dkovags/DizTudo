<?php
declare(strict_types=1);

namespace DizTudo\Http;

/** Cookie da sessão: HttpOnly, Secure, SameSite=Lax, restrito ao caminho da API. */
final class Cookies
{
    public function __construct(
        private readonly string $nome,
        private readonly string $caminho,
        private readonly int $dias,
        private readonly bool $seguro,
    ) {
    }

    public function ler(Request $r): ?string
    {
        $v = $r->cookies[$this->nome] ?? null;
        return is_string($v) && preg_match('/^[A-Za-z0-9_-]{20,100}$/', $v) ? $v : null;
    }

    public function sessao(string $token): string
    {
        return $this->montar($token, $this->dias * 86400);
    }

    public function apagar(): string
    {
        return $this->montar('', 0);
    }

    private function montar(string $valor, int $maxAge): string
    {
        return sprintf('%s=%s; Path=%s; Max-Age=%d; HttpOnly; SameSite=Lax%s',
            $this->nome, $valor, $this->caminho ?: '/', $maxAge, $this->seguro ? '; Secure' : '');
    }
}
