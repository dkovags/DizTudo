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

    /**
     * Lê vários objetos ao mesmo tempo (até $simultaneos conexões).
     * @param list<string> $objetos
     * @return array<string, string|\RuntimeException> objeto => conteúdo, ou o erro daquele objeto
     */
    public function lerVarios(array $objetos, int $simultaneos = 6): array
    {
        $r = [];
        foreach (array_chunk(array_values(array_unique($objetos)), max(1, $simultaneos)) as $grupo) {
            $mh = curl_multi_init();
            $hs = [];
            foreach ($grupo as $o) { $hs[$o] = $this->preparar('GET', $o, ''); curl_multi_add_handle($mh, $hs[$o]); }
            do {
                $st = curl_multi_exec($mh, $ativos);
                if ($ativos) curl_multi_select($mh, 1.0);
            } while ($ativos && $st === CURLM_OK);
            foreach ($hs as $o => $ch) {
                $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                $corpo = (string)curl_multi_getcontent($ch);
                $r[$o] = $status === 200 ? $corpo : new \RuntimeException("armazenamento não entregou $o (" . ($status ?: curl_error($ch)) . ')');
                curl_multi_remove_handle($mh, $ch);
                curl_close($ch);
            }
            curl_multi_close($mh);
        }
        return $r;
    }

    /**
     * Grava vários objetos ao mesmo tempo (até $simultaneos conexões).
     * @param array<string, array{0:string, 1:string}> $objetos objeto => [conteúdo, tipo]
     * @return array<string, true|\RuntimeException> objeto => true, ou o erro daquele objeto
     */
    public function guardarVarios(array $objetos, int $simultaneos = 6): array
    {
        $r = [];
        foreach (array_chunk($objetos, max(1, $simultaneos), true) as $grupo) {
            $mh = curl_multi_init();
            $hs = [];
            foreach ($grupo as $o => [$corpo, $tipo]) { $hs[$o] = $this->preparar('PUT', (string)$o, $corpo, ['content-type' => $tipo]); curl_multi_add_handle($mh, $hs[$o]); }
            do {
                $st = curl_multi_exec($mh, $ativos);
                if ($ativos) curl_multi_select($mh, 1.0);
            } while ($ativos && $st === CURLM_OK);
            foreach ($hs as $o => $ch) {
                $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                $r[$o] = $status === 200 ? true : new \RuntimeException('armazenamento recusou (' . ($status ?: curl_error($ch)) . '): '
                    . mb_substr(strip_tags((string)curl_multi_getcontent($ch)), 0, 200));
                curl_multi_remove_handle($mh, $ch);
                curl_close($ch);
            }
            curl_multi_close($mh);
        }
        return $r;
    }

    /** @return array{0:int,1:string} */
    private function requisitar(string $metodo, string $objeto, string $corpo, array $extra = []): array
    {
        $ch = $this->preparar($metodo, $objeto, $corpo, $extra);
        $resp = (string)curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $erro = curl_error($ch);
        curl_close($ch);
        if ($status === 0) throw new \RuntimeException('sem resposta do armazenamento: ' . $erro);
        return [$status, $resp];
    }

    /** Pedido assinado (SigV4), pronto para executar. */
    private function preparar(string $metodo, string $objeto, string $corpo, array $extra = []): \CurlHandle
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
        return $ch;
    }
}
