<?php
declare(strict_types=1);

namespace DizTudo\Infra\Db;

/**
 * Endpoint HTTP do Neon (https://<host>/sql, porta 443). Serve em hospedagens que bloqueiam a porta 5432
 * ou não têm pdo_pgsql. Cada consulta é uma requisição; numa transação, as escritas são acumuladas e
 * enviadas juntas como um lote transacional no commit.
 */
final class NeonHttpDatabase implements Database
{
    private string $endpoint;
    /** @var list<array{query:string,params:list<?string>}>|null */
    private ?array $lote = null;

    public function __construct(private readonly string $url, private readonly int $timeout = 20)
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (!$host) throw new \RuntimeException('db.url inválida');
        $this->endpoint = 'https://' . $host . '/sql';
    }

    private function enviar(array $corpo): array
    {
        $ch = curl_init($this->endpoint);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Neon-Connection-String: ' . $this->url,
                'Neon-Raw-Text-Output: true',
                'Neon-Array-Mode: false',
            ],
            CURLOPT_POSTFIELDS => json_encode($corpo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ]);
        $resp = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $erro = curl_error($ch);
        curl_close($ch);
        if ($resp === false) throw new ErroBanco('Sem resposta do banco: ' . $erro);
        $j = json_decode((string)$resp, true);
        if ($status !== 200) throw ErroBanco::deNeon(is_array($j) ? $j : ['message' => (string)$resp]);
        return $j;
    }

    private function preparar(string $sql, array $params): array
    {
        return ['query' => Valores::numerarMarcadores($sql),
            'params' => array_map([Valores::class, 'param'], array_values($params))];
    }

    public function query(string $sql, array $params = []): array
    {
        $r = $this->enviar($this->preparar($sql, $params));
        return $r['rows'] ?? [];
    }

    public function one(string $sql, array $params = []): ?array
    {
        return $this->query($sql, $params)[0] ?? null;
    }

    public function execute(string $sql, array $params = []): void
    {
        if ($this->lote !== null) {
            $this->lote[] = $this->preparar($sql, $params);
            return;
        }
        $this->enviar($this->preparar($sql, $params));
    }

    public function transaction(callable $fn): mixed
    {
        if ($this->lote !== null) return $fn();
        $this->lote = [];
        try {
            $r = $fn();
            $lote = $this->lote;
            $this->lote = null;
            if ($lote) $this->enviar(['queries' => $lote]);
            return $r;
        } finally {
            $this->lote = null;
        }
    }
}
