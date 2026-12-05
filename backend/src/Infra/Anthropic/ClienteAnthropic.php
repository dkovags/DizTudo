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
        $ch = curl_init(self::URL);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeout,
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
        if ($status === 429 || $status === 529) throw new \DizTudo\Infra\Ia\ErroIa('A IA está sobrecarregada; tente de novo em instantes.', true);
        if ($status !== 200 || !is_array($j)) throw new \DizTudo\Infra\Ia\ErroIa('A IA não respondeu (' . $status . ').');
        $texto = '';
        foreach ($j['content'] ?? [] as $b) if (($b['type'] ?? '') === 'text') $texto .= $b['text'];
        return ['texto' => $texto, 'entrada' => (int)($j['usage']['input_tokens'] ?? 0), 'saida' => (int)($j['usage']['output_tokens'] ?? 0)];
    }
}
