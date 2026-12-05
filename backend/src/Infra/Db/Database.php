<?php
declare(strict_types=1);

namespace DizTudo\Infra\Db;

/**
 * Acesso ao Postgres. Os comandos usam "?" como marcador; os valores voltam como texto (ou null),
 * nos dois drivers, e os repositórios convertem os tipos (ver Valores).
 */
interface Database
{
    /** @return list<array<string, ?string>> */
    public function query(string $sql, array $params = []): array;

    /** @return array<string, ?string>|null */
    public function one(string $sql, array $params = []): ?array;

    /** Comando sem retorno. Dentro de transaction() o driver HTTP o acumula e envia tudo junto no fim. */
    public function execute(string $sql, array $params = []): void;

    /**
     * Executa $fn numa transação. Leituras feitas dentro dela devem vir antes das escritas
     * (no driver HTTP as escritas só chegam ao banco no commit, todas de uma vez).
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public function transaction(callable $fn): mixed;
}
