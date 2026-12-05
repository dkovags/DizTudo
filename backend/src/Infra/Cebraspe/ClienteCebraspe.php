<?php
declare(strict_types=1);

namespace DizTudo\Infra\Cebraspe;

use DizTudo\Domain\RegrasAcervo;

/** Leitura pública do site da Cebraspe: lista de concursos por fase, detalhes de cada concurso e download de arquivos. */
final class ClienteCebraspe
{
    private const API = 'https://apis.cebraspe.org.br/cebraspe/eventos';
    private const AGENTE = 'DizTudo/1.0 (estudo pessoal; kovags.com)';

    /** @return array<int,array> eventos resumidos da fase (encerrado, em-andamento, inscricoes-abertas, novos) */
    public function listar(string $fase): array
    {
        $j = $this->json(self::API . '/tipo/concursos/fase/' . rawurlencode($fase));
        return is_array($j) && isset($j[0]['eventos']) ? $j[0]['eventos'] : [];
    }

    public function detalhar(string $codigo): ?array
    {
        $j = $this->json(self::API . '/' . rawurlencode($codigo));
        return is_array($j) ? $j : null;
    }

    /** Baixa um arquivo oficial (só cdn.cebraspe.org.br). @return array{bytes:string, tipo:?string} */
    public function baixar(string $url, int $maxBytes = 40_000_000): array
    {
        if (!RegrasAcervo::urlPermitida($url)) throw new \RuntimeException('endereço fora do site da banca');
        [$status, $corpo, $tipo] = $this->get($url, 120, $maxBytes);
        if ($status !== 200) throw new \RuntimeException("download falhou ($status)");
        return ['bytes' => $corpo, 'tipo' => $tipo];
    }

    private function json(string $url): mixed
    {
        [$status, $corpo] = $this->get($url, 30, 20_000_000);
        if ($status === 204 || $status === 404) return null;
        if ($status !== 200) throw new \RuntimeException("API da banca respondeu $status");
        return json_decode($corpo, true);
    }

    /** @return array{0:int,1:string,2:?string} */
    private function get(string $url, int $timeout, int $maxBytes): array
    {
        $ch = curl_init($url);
        $buf = '';
        curl_setopt_array($ch, [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_USERAGENT => self::AGENTE,
            CURLOPT_HTTPHEADER => ['Accept: application/json, application/pdf, */*'],
            CURLOPT_WRITEFUNCTION => function ($ch, $dados) use (&$buf, $maxBytes) {
                $buf .= $dados;
                return strlen($buf) > $maxBytes ? 0 : strlen($dados);
            },
        ]);
        curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $tipo = curl_getinfo($ch, CURLINFO_CONTENT_TYPE) ?: null;
        $erro = curl_error($ch);
        curl_close($ch);
        if ($status === 0) throw new \RuntimeException('sem resposta da banca: ' . $erro);
        return [$status, $buf, $tipo];
    }
}
