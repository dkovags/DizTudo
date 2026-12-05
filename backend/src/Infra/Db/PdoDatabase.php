<?php
declare(strict_types=1);

namespace DizTudo\Infra\Db;

use PDO;

/** Conexão direta (porta 5432) com pdo_pgsql. */
final class PdoDatabase implements Database
{
    private ?PDO $pdo = null;

    public function __construct(private readonly string $url)
    {
    }

    private function pdo(): PDO
    {
        if ($this->pdo) return $this->pdo;
        $u = parse_url($this->url);
        if (!$u || empty($u['host'])) throw new \RuntimeException('db.url inválida');
        parse_str($u['query'] ?? '', $q);
        $host = $u['host'];
        // libpq antigo não envia SNI; o Neon aceita o id do endpoint em "options"
        $endpoint = explode('.', $host)[0];
        $endpoint = preg_replace('/-pooler$/', '', $endpoint);
        $dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s;sslmode=%s', $host, $u['port'] ?? 5432,
            ltrim($u['path'] ?? '/neondb', '/'), $q['sslmode'] ?? 'require');
        if (str_ends_with($host, '.neon.tech')) $dsn .= ";options='endpoint=$endpoint'";   // fora do Neon (testes locais), sem a opção
        $this->pdo = new PDO($dsn, urldecode($u['user'] ?? ''), urldecode($u['pass'] ?? ''), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => true,        // compatível com o pooler (PgBouncer) do Neon
            PDO::ATTR_STRINGIFY_FETCHES => true,
        ]);
        return $this->pdo;
    }

    private function rodar(string $sql, array $params): \PDOStatement
    {
        try {
            $st = $this->pdo()->prepare($sql);
            $st->execute(array_map([Valores::class, 'param'], array_values($params)));
            return $st;
        } catch (\PDOException $e) {
            throw ErroBanco::dePdo($e);
        }
    }

    public function query(string $sql, array $params = []): array
    {
        $linhas = $this->rodar($sql, $params)->fetchAll();
        // booleanos vêm como bool; o resto, texto. Uniformiza para texto, como no driver HTTP.
        foreach ($linhas as &$l) foreach ($l as &$v) if (is_bool($v)) $v = $v ? 't' : 'f';
        return $linhas;
    }

    public function one(string $sql, array $params = []): ?array
    {
        return $this->query($sql, $params)[0] ?? null;
    }

    public function execute(string $sql, array $params = []): void
    {
        $this->rodar($sql, $params);
    }

    public function transaction(callable $fn): mixed
    {
        $pdo = $this->pdo();
        if ($pdo->inTransaction()) return $fn();
        $pdo->beginTransaction();
        try {
            $r = $fn();
            $pdo->commit();
            return $r;
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }
}
