<?php
declare(strict_types=1);

namespace DizTudo\Infra\Db;

final class ErroBanco extends \RuntimeException
{
    public ?string $sqlstate = null;
    public ?string $restricao = null;

    public static function dePdo(\PDOException $e): self
    {
        $x = new self($e->getMessage(), 0, $e);
        $x->sqlstate = $e->errorInfo[0] ?? null;
        if (preg_match('/constraint "([^"]+)"/', $e->getMessage(), $m)) $x->restricao = $m[1];
        return $x;
    }

    public static function deNeon(array $j): self
    {
        $x = new self((string)($j['message'] ?? 'erro no banco'));
        $x->sqlstate = $j['code'] ?? null;
        $x->restricao = $j['constraint'] ?? null;
        return $x;
    }

    public function violouUnicidade(): bool
    {
        return $this->sqlstate === '23505';
    }

    public function violouRestricao(): bool
    {
        return $this->sqlstate !== null && str_starts_with($this->sqlstate, '23');
    }
}
