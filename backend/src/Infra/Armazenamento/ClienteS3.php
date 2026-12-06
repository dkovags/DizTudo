<?php
declare(strict_types=1);

namespace DizTudo\Infra\Armazenamento;

/**
 * Cliente S3 mínimo (assinatura AWS SigV4, endereço no estilo de caminho), sem dependências.
 * Usado com o armazenamento de objetos do Neon para guardar os PDFs do acervo.
 */
final class ClienteS3
{
    public function __construct(
        private readonly string $endpoint,     // ex.: https://br-xxx.storage.c-16.us-east-1.aws.neon.tech
        private readonly string $regiao,
        private readonly string $chave,
        private readonly string $segredo,
        private readonly string $bucket,
    ) {
    }

    public function guardar(string $objeto, string $corpo, string $tipo = 'application/pdf'): void
    {
        [$status, $resp] = $this->requisitar('PUT', $objeto, $corpo, ['content-type' => $tipo]);
        if ($status !== 200) throw new \RuntimeException("armazenamento recusou ($status): " . mb_substr(strip_tags($resp), 0, 200));
    }

    public function ler(string $objeto): string
    {
        [$status, $resp] = $this->requisitar('GET', $objeto, '');
        if ($status !== 200) throw new \RuntimeException("armazenamento não entregou $objeto ($status)");
        return $resp;
    }

    public function existe(string $objeto): bool
    {
        [$status] = $this->requisitar('HEAD', $objeto, '');
        return $status === 200;
    }

    /** @return array{0:int,1:string} */
    private function requisitar(string $metodo, string $objeto, string $corpo, array $extra = []): array
    {
        $host = parse_url($this->endpoint, PHP_URL_HOST);
        $caminho = '/' . rawurlencode($this->bucket) . '/' . implode('/', array_map('rawurlencode', explode('/', $objeto)));
        $agora = gmdate('Ymd\THis\Z');
        $dia = substr($agora, 0, 8);
        $hashCorpo = hash('sha256', $corpo);
        $cab = ['host' => $host, 'x-amz-content-sha256' => $hashCorpo, 'x-amz-date' => $agora] + $extra;
        ksort($cab);
        $canonicos = '';
        foreach ($cab as $k => $v) $canonicos .= strtolower($k) . ':' . trim((string)$v) . "\n";
        $assinados = implode(';', array_map('strtolower', array_keys($cab)));
        $pedido = implode("\n", [$metodo, $caminho, '', $canonicos, $assinados, $hashCorpo]);
        $escopo = "$dia/{$this->regiao}/s3/aws4_request";
        $texto = implode("\n", ['AWS4-HMAC-SHA256', $agora, $escopo, hash('sha256', $pedido)]);
        $k = hash_hmac('sha256', $dia, 'AWS4' . $this->segredo, true);
        $k = hash_hmac('sha256', $this->regiao, $k, true);
        $k = hash_hmac('sha256', 's3', $k, true);
        $k = hash_hmac('sha256', 'aws4_request', $k, true);
        $assinatura = hash_hmac('sha256', $texto, $k);
        $linhas = [];
        foreach ($cab as $n => $v) if ($n !== 'host') $linhas[] = "$n: $v";
        $linhas[] = "Authorization: AWS4-HMAC-SHA256 Credential={$this->chave}/$escopo, SignedHeaders=$assinados, Signature=$assinatura";
        $ch = curl_init(rtrim($this->endpoint, '/') . $caminho);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $metodo,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 180,
            CURLOPT_HTTPHEADER => $linhas,
            CURLOPT_NOBODY => $metodo === 'HEAD',
        ]);
        if ($metodo === 'PUT') curl_setopt($ch, CURLOPT_POSTFIELDS, $corpo);
        $resp = (string)curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $erro = curl_error($ch);
        curl_close($ch);
        if ($status === 0) throw new \RuntimeException('sem resposta do armazenamento: ' . $erro);
        return [$status, $resp];
    }
}
