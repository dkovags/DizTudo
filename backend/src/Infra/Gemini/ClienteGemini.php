<?php
declare(strict_types=1);

namespace DizTudo\Infra\Gemini;

use DizTudo\Infra\Ia\ErroIa;
use DizTudo\Infra\Ia\Modelo;

/**
 * Cliente mínimo da API do Gemini (generateContent), sem dependências. A chave fica só no servidor.
 * No nível gratuito do Google, os pedidos podem ser usados para melhorar os produtos do Google.
 */
final class ClienteGemini implements Modelo
{
    private const URL = 'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent';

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
        $ch = curl_init(sprintf(self::URL, rawurlencode($this->modelo)));
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'x-goog-api-key: ' . $this->chave],
            CURLOPT_POSTFIELDS => json_encode([
                'contents' => [['role' => 'user', 'parts' => [['text' => $prompt]]]],
                'generationConfig' => ['maxOutputTokens' => $this->maxTokens],
            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]);
        $resp = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $j = is_string($resp) ? json_decode($resp, true) : null;
        if ($status === 429 || $status === 503) throw self::erroLimite($status, $j);
        if ($status !== 200 || !is_array($j)) {
            $msg = is_array($j) ? (string)($j['error']['message'] ?? '') : '';
            throw new ErroIa('A IA não respondeu (' . $status . ')' . ($msg !== '' ? ': ' . mb_substr($msg, 0, 200) : '') . '.');
        }
        return self::lerResposta($j);
    }

    /**
     * Erro de limite (429) ou sobrecarga (503) com o que o Google informou: status, cota estourada e espera pedida.
     * Sem isso não dá para saber se é o limite por minuto, o diário ou o modelo sobrecarregado.
     */
    public static function erroLimite(int $status, ?array $j): ErroIa
    {
        $e = is_array($j['error'] ?? null) ? $j['error'] : [];
        $cotas = [];
        $espera = null;
        foreach ((array)($e['details'] ?? []) as $d) {
            if (!is_array($d)) continue;
            $tipo = (string)($d['@type'] ?? '');
            if (str_ends_with($tipo, 'QuotaFailure')) {
                foreach ((array)($d['violations'] ?? []) as $v) {
                    if (is_array($v) && !empty($v['quotaId'])) $cotas[] = (string)$v['quotaId'];
                }
            } elseif (str_ends_with($tipo, 'RetryInfo') && preg_match('/^(\d+(?:\.\d+)?)s$/', (string)($d['retryDelay'] ?? ''), $m)) {
                $espera = (int)ceil((float)$m[1]);
            }
        }
        $diaria = (bool)array_filter($cotas, fn($c) => stripos($c, 'PerDay') !== false);
        $partes = ['HTTP ' . $status . (!empty($e['status']) ? ' ' . $e['status'] : '')];
        if ($cotas) $partes[] = 'cota ' . implode(', ', array_unique($cotas));
        if ($espera !== null) $partes[] = "pede esperar {$espera} s";
        $msg = trim((string)($e['message'] ?? ''));
        $texto = ($status === 503 ? 'A IA está sobrecarregada' : ($diaria ? 'A IA atingiu a cota diária gratuita' : 'A IA atingiu o limite gratuito do momento'))
            . ' (' . implode('; ', $partes) . ')' . ($msg !== '' ? ': ' . mb_substr(preg_replace('/\s+/', ' ', $msg), 0, 240) : '') . '.';
        return new ErroIa($texto, true, $espera, $diaria);
    }

    /** @return array{texto:string, entrada:int, saida:int} */
    public static function lerResposta(array $j): array
    {
        $texto = '';
        foreach ($j['candidates'][0]['content']['parts'] ?? [] as $p) {
            if (isset($p['text']) && empty($p['thought'])) $texto .= $p['text'];
        }
        if ($texto === '') throw new ErroIa('A IA não devolveu texto (' . ($j['candidates'][0]['finishReason'] ?? $j['promptFeedback']['blockReason'] ?? 'sem motivo') . ').');
        return ['texto' => $texto, 'entrada' => (int)($j['usageMetadata']['promptTokenCount'] ?? 0),
            'saida' => (int)($j['usageMetadata']['candidatesTokenCount'] ?? 0)];
    }
}
