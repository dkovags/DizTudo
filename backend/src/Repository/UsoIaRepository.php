<?php
declare(strict_types=1);

namespace DizTudo\Repository;

use DizTudo\Infra\Db\Database;

/** Contagem diária de chamadas à IA por usuário (limite de custo). */
final class UsoIaRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function usadasHoje(string $usuarioId): int
    {
        $l = $this->db->one("select chamadas from diztudo.ia_uso where usuario_id = ?::uuid and dia = (now() at time zone 'America/Sao_Paulo')::date", [$usuarioId]);
        return (int)($l['chamadas'] ?? 0);
    }

    public function registrar(string $usuarioId, int $tokensEntrada, int $tokensSaida): void
    {
        $this->db->execute(
            "insert into diztudo.ia_uso (usuario_id, dia, chamadas, tokens_entrada, tokens_saida)
             values (?::uuid, (now() at time zone 'America/Sao_Paulo')::date, 1, ?, ?)
             on conflict (usuario_id, dia) do update set chamadas = diztudo.ia_uso.chamadas + 1,
               tokens_entrada = diztudo.ia_uso.tokens_entrada + excluded.tokens_entrada,
               tokens_saida = diztudo.ia_uso.tokens_saida + excluded.tokens_saida",
            [$usuarioId, $tokensEntrada, $tokensSaida]);
    }
}
