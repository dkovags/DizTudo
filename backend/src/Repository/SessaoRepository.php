<?php
declare(strict_types=1);

namespace DizTudo\Repository;

use DizTudo\Infra\Db\Database;

/** Sessões (só o sha256 do token fica no banco) e estados do login Google (state + PKCE, uso único). */
final class SessaoRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function criar(string $tokenHash, string $usuarioId, int $dias, ?string $ip, ?string $agente, ?string $tokenRegistro = null): void
    {
        $this->db->execute("delete from diztudo.sessoes where expira_em < now()");
        $this->db->execute(
            "insert into diztudo.sessoes (token_hash, usuario_id, expira_em, ip, agente, token_registro) values (?, ?::uuid, now() + (? || ' days')::interval, ?, ?, ?)",
            [$tokenHash, $usuarioId, (string)$dias, $ip, $agente ? mb_substr($agente, 0, 300) : null,
                $tokenRegistro !== null && strlen($tokenRegistro) < 4096 ? $tokenRegistro : null]);
    }

    /** Devolve o token de registro da sessão e o apaga (uso único). */
    public function consumirTokenRegistro(string $tokenHash): ?string
    {
        $l = $this->db->one(
            'with v as (select token_hash, token_registro from diztudo.sessoes
                        where token_hash = ? and expira_em > now() and token_registro is not null)
             update diztudo.sessoes s set token_registro = null from v where s.token_hash = v.token_hash
             returning v.token_registro', [$tokenHash]);
        return $l['token_registro'] ?? null;
    }

    /** @return array{id:string,email:string,nome:?string}|null */
    public function usuarioDaSessao(string $tokenHash): ?array
    {
        return $this->db->one(
            'select u.id, u.email, u.nome from diztudo.sessoes s join diztudo.usuarios u on u.id = s.usuario_id
             where s.token_hash = ? and s.expira_em > now()', [$tokenHash]);
    }

    /** Renova a sessão com o uso (no máximo uma escrita por dia). Devolve true quando renovou. */
    public function renovar(string $tokenHash, int $dias): bool
    {
        return (bool)$this->db->one(
            "update diztudo.sessoes set expira_em = now() + (? || ' days')::interval
             where token_hash = ? and expira_em > now() and expira_em < now() + (? || ' days')::interval - interval '1 day'
             returning 1 as ok", [(string)$dias, $tokenHash, (string)$dias]);
    }

    public function apagar(string $tokenHash): void
    {
        $this->db->execute('delete from diztudo.sessoes where token_hash = ?', [$tokenHash]);
    }

    public function guardarEstadoOAuth(string $estadoHash, string $verificador, string $volta): void
    {
        $this->db->execute("delete from diztudo.oauth_estados where expira_em < now()");
        $this->db->execute("insert into diztudo.oauth_estados (estado_hash, verificador, volta, expira_em) values (?, ?, ?, now() + interval '10 minutes')",
            [$estadoHash, $verificador, $volta]);
    }

    /** @return array{verificador:string,volta:string}|null */
    public function consumirEstadoOAuth(string $estadoHash): ?array
    {
        return $this->db->one('delete from diztudo.oauth_estados where estado_hash = ? and expira_em > now() returning verificador, volta', [$estadoHash]);
    }
}
