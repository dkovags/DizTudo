<?php
declare(strict_types=1);

namespace DizTudo\Application;

/** Quem está fazendo a requisição: usuário da sessão e se é o dono. */
final class Contexto
{
    public function __construct(
        public readonly string $usuarioId,
        public readonly string $email,
        public readonly ?string $nome,
        public readonly bool $admin,
    ) {
    }

    public function paraApi(): array
    {
        return ['uid' => $this->usuarioId, 'email' => $this->email, 'nome' => $this->nome, 'admin' => $this->admin];
    }
}
