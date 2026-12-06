<?php
declare(strict_types=1);

namespace DizTudo\Infra\Cesgranrio;

use DizTudo\Domain\RegrasAcervo;

/**
 * Leitura do portal de concursos da Fundação Cesgranrio (concursos.cesgranrio.org.br), que publica uma API JSON aberta:
 * /api/PortalEventos lista os concursos e /api/PortalEventoConteudos/publico/{id} traz as publicações de cada um, com
 * os links dos PDFs (endereços assinados, válidos por anos). O portal só tem os concursos de 2023 em diante; os antigos
 * vêm do agregador. Sem robots.txt no site; o cliente se identifica e espera entre as requisições.
 */
final class ClienteCesgranrio
{
    private const BASE = 'https://concursos.cesgranrio.org.br';
    private const AGENTE = 'DizTudo/1.0 (estudo pessoal; kovags.com)';

    /** @return list<array{id:int, nome:string, inicio:?string, fim:?string}> */
    public function listar(): array
    {
        $r = [];
        for ($p = 1; $p <= 20; $p++) {
            $d = $this->json("/api/PortalEventos?pageSize=100&page=$p")['data'] ?? [];
            foreach ($d['items'] ?? [] as $e) {
                $r[(int)$e['id']] ??= ['id' => (int)$e['id'], 'nome' => trim((string)($e['nomeFantasia'] ?? $e['nome'] ?? '')),
                    'inicio' => isset($e['dataInicio']) ? substr((string)$e['dataInicio'], 0, 10) : null,
                    'fim' => isset($e['dataFim']) ? substr((string)$e['dataFim'], 0, 10) : null];
            }
            if (empty($d['hasNextPage'])) break;
        }
        return array_values($r);
    }

    /** @return list<array{nome_arquivo:string, tipo:string, url:string, rotulo:string, data:?string}> */
    public function arquivos(int $id): array
    {
        return self::lerArquivos($this->json("/api/PortalEventoConteudos/publico/$id"));
    }

    /** Lê a resposta da API de publicações de um concurso (separado da rede para os testes). */
    public static function lerArquivos(array $resposta): array
    {
        $arquivos = [];
        foreach ($resposta['data'] ?? [] as $item) {
            $titulo = trim((string)preg_replace('/\s+/u', ' ', (string)($item['titulo'] ?? '')));
            $data = preg_match('#(\d{2}/\d{2}/\d{4})#', $titulo, $m) ? RegrasAcervo::data($m[1]) : null;
            preg_match_all('#<a\s[^>]*href="([^"]+)"[^>]*>(.*?)</a>#is', (string)($item['texto'] ?? ''), $links, PREG_SET_ORDER);
            foreach ($links as [, $href, $texto]) {
                $href = html_entity_decode($href, ENT_QUOTES | ENT_HTML5);
                if (!RegrasAcervo::urlPermitida($href)) continue;   // links para o login e outros sites ficam de fora
                $rotulo = trim((string)preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($texto), ENT_QUOTES | ENT_HTML5)));
                $nomeArq = basename((string)parse_url($href, PHP_URL_PATH));
                $arquivos[$nomeArq] ??= ['nome_arquivo' => $nomeArq, 'tipo' => RegrasAcervo::tipoCesgranrio($titulo, $rotulo),
                    'url' => $href, 'rotulo' => mb_substr($titulo . ($rotulo !== '' ? " – $rotulo" : ''), 0, 300), 'data' => $data];
            }
        }
        return array_values($arquivos);
    }

    public function baixar(string $url, int $maxBytes = 150_000_000): array
    {
        if (!RegrasAcervo::urlPermitida($url)) throw new \RuntimeException('endereço fora do site permitido');
        $ch = curl_init($url);
        $buf = '';
        curl_setopt_array($ch, [CURLOPT_TIMEOUT => 240, CURLOPT_USERAGENT => self::AGENTE, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_WRITEFUNCTION => function ($ch, $d) use (&$buf, $maxBytes) { $buf .= $d; return strlen($buf) > $maxBytes ? 0 : strlen($d); }]);
        curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($status !== 200) throw new \RuntimeException("download falhou ($status)");
        usleep(700_000);
        return ['bytes' => $buf, 'tipo' => null];
    }

    private function json(string $caminho): array
    {
        $ch = curl_init(self::BASE . $caminho);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 40, CURLOPT_USERAGENT => self::AGENTE,
            CURLOPT_HTTPHEADER => ['Accept: application/json']]);
        $corpo = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($status !== 200 || !is_string($corpo)) throw new \RuntimeException("Cesgranrio respondeu $status em $caminho");
        usleep(700_000);
        $d = json_decode($corpo, true);
        if (!is_array($d)) throw new \RuntimeException("resposta inválida da Cesgranrio em $caminho");
        return $d;
    }
}
