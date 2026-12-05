<?php
declare(strict_types=1);

namespace DizTudo\Repository;

use DizTudo\Infra\Db\Database;

final class UsuarioRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /** Cria ou atualiza o usuário que acabou de entrar pelo Google. @return string id */
    public function registrarLogin(string $email, ?string $nome, ?string $foto, ?string $googleSub): string
    {
        $l = $this->db->one(
            'insert into diztudo.usuarios (email, nome, foto, google_sub, ultimo_acesso) values (?, ?, ?, ?, now())
             on conflict (email) do update set nome = coalesce(excluded.nome, diztudo.usuarios.nome),
               foto = coalesce(excluded.foto, diztudo.usuarios.foto),
               google_sub = coalesce(excluded.google_sub, diztudo.usuarios.google_sub), ultimo_acesso = now()
             returning id', [$email, $nome, $foto, $googleSub]);
        return (string)$l['id'];
    }

    /** Quem pode entrar: e-mails da tabela diztudo.autorizados. */
    public function autorizado(string $email): bool
    {
        return (bool)$this->db->one('select 1 as ok from diztudo.autorizados where lower(email) = lower(?)', [$email]);
    }
}
