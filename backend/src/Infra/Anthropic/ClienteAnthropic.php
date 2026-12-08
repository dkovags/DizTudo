<?php
declare(strict_types=1);

namespace DizTudo\Infra\Anthropic;

/** Cliente mínimo da API de mensagens da Anthropic (sem dependências). A chave fica só no servidor. */
final class ClienteAnthropic implements \DizTudo\Infra\Ia\Modelo
{
    private const URL = 'https://api.anthropic.com/v1/messages';

    public function __construct(
        private readonly string $chave,
        private readonly string $modelo,
        private readonly int $maxTokens = 8000,
        private readonly int $timeout = 120,
    ) {
    }

    /** @return array{texto:string, entrada:int, saida:int} */
    public function enviar(string $prompt): array
    {
        $espera = null;
        $ch = curl_init(self::URL);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_HEADERFUNCTION => function ($c, string $h) use (&$espera) {
                if (preg_match('/^retry-after:\s*(\d+)/i', $h, $m)) $espera = (int)$m[1];
                return strlen($h);
            },
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'x-api-key: ' . $this->chave,
                'anthropic-version: 2023-06-01',
            ],
            CURLOPT_POSTFIELDS => json_encode([
                'model' => $this->modelo,
                'max_tokens' => $this->maxTokens,
                'messages' => [['role' => 'user', 'content' => $prompt]],
            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]);
        $resp = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $j = is_string($resp) ? json_decode($resp, true) : null;
        if ($status !== 200 || !is_array($j)) throw self::erro((int)$status, $j, $espera);
        $texto = '';
        foreach ($j['content'] ?? [] as $b) if (($b['type'] ?? '') === 'text') $texto .= $b['text'];
        return ['texto' => $texto, 'entrada' => (int)($j['usage']['input_tokens'] ?? 0), 'saida' => (int)($j['usage']['output_tokens'] ?? 0)];
    }

    /**
     * Erro da API com o tipo e a mensagem da Anthropic. Limite (429) e sobrecarga (529) são passageiros, com a espera do
     * cabeçalho retry-after; créditos esgotados param a rodada (marcados como diários: repetir não adianta).
     */
    public static function erro(int $status, ?array $j, ?int $espera = null): \DizTudo\Infra\Ia\ErroIa
    {
        $tipo = (string)($j['error']['type'] ?? '');
        $msg = trim((string)($j['error']['message'] ?? ''));
        $det = 'HTTP ' . $status . ($tipo !== '' ? " $tipo" : '') . ($msg !== '' ? ': ' . mb_substr(preg_replace('/\s+/', ' ', $msg), 0, 240) : '');
        if (stripos($msg, 'credit balance') !== false || $status === 402) {
            return new \DizTudo\Infra\Ia\ErroIa("Os créditos da API acabaram ($det).", true, null, true);
        }
        if ($status === 429 || $status === 529 || $status === 503 || $tipo === 'overloaded_error' || $tipo === 'rate_limit_error') {
            return new \DizTudo\Infra\Ia\ErroIa(($status === 429 ? 'A IA atingiu o limite de pedidos' : 'A IA está sobrecarregada') . " ($det).", true, $espera);
        }
        return new \DizTudo\Infra\Ia\ErroIa("A IA não respondeu ($det).");
    }
}
