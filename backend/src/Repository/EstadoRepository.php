<?php
declare(strict_types=1);

namespace DizTudo\Repository;

use DizTudo\Infra\Db\Database;
use DizTudo\Infra\Db\Json;
use DizTudo\Infra\Db\Valores;

/**
 * Documento de estudo de cada usuário (diztudo.estado_usuario): dados e provas em jsonb.
 * Toda consulta filtra pelo usuario_id da sessão; não há como ler ou gravar a linha de outro usuário.
 */
final class EstadoRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /** @return array{dados:mixed,provas:mixed,versao:int,atualizado_em:string}|null */
    public function ler(string $usuarioId): ?array
    {
        $l = $this->db->one(
            'select dados::text as dados, provas::text as provas, versao, atualizado_em::text as atualizado_em
             from diztudo.estado_usuario where usuario_id = ?::uuid', [$usuarioId]);
        if (!$l) return null;
        return ['dados' => Valores::json($l['dados']), 'provas' => Valores::json($l['provas']),
            'versao' => (int)$l['versao'], 'atualizado_em' => (string)$l['atualizado_em']];
    }

    public function criarVazio(string $usuarioId): void
    {
        $this->db->execute('insert into diztudo.estado_usuario (usuario_id) values (?::uuid) on conflict (usuario_id) do nothing', [$usuarioId]);
    }

    /**
     * Traz o estado da versão anterior (Data API do Neon) quando ainda não houve gravação pela API
     * ou quando a versão anterior foi usada depois (é mais nova). Devolve true se trouxe.
     */
    public function trazerLegado(string $usuarioId, string $email): bool
    {
        return (bool)$this->db->one(
            "insert into diztudo.estado_usuario as d (usuario_id, dados, provas, versao, atualizado_em)
             select ?::uuid, l.dados, coalesce(l.provas, '[]'::jsonb), 0, l.atualizado_em
             from diztudo.estado_legado(?) l
             where jsonb_typeof(l.dados) = 'object' and l.dados <> '{}'::jsonb
             on conflict (usuario_id) do update set dados = excluded.dados, provas = excluded.provas,
               atualizado_em = excluded.atualizado_em
             where d.versao = 0 or excluded.atualizado_em > d.atualizado_em
             returning 1 as ok", [$usuarioId, $email]);
    }

    public function gravar(string $usuarioId, string $campo, mixed $valor): int
    {
        if (!in_array($campo, ['dados', 'provas'], true)) throw new \InvalidArgumentException('campo');
        $l = $this->db->one(
            "update diztudo.estado_usuario set $campo = ?::jsonb, versao = versao + 1, atualizado_em = now()
             where usuario_id = ?::uuid returning versao", [Json::codificar($valor), $usuarioId]);
        return (int)($l['versao'] ?? 0);
    }
}
