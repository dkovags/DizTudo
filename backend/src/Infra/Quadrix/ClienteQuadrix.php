<?php
declare(strict_types=1);

namespace DizTudo\Infra\Quadrix;

use DizTudo\Domain\RegrasAcervo;

/**
 * Leitura do site do Instituto Quadrix (quadrix.org.br). As listas de concursos (inscrições abertas, em breve,
 * em andamento e encerrados: /?situacao=abertas|6|1|3&pg=N) têm 4 destaques repetidos em toda página e cada concurso lista seus anexos
 * (editais, gabaritos e o ZIP "Provas aplicadas") em anexos-r2.selecao.net.br ou anexos.cdn.selecao.net.br. O robots.txt libera o site
 * para agentes em geral; o cliente se identifica e espera entre as requisições.
 */
final class ClienteQuadrix
{
    private const BASE = 'https://quadrix.org.br';
    private const AGENTE = 'DizTudo/1.0 (estudo pessoal; kovags.com)';

    /** Situações da lista do site e a fase correspondente no acervo (as abertas primeiro: os destaques repetidos ficam com elas). */
    private const SITUACOES = ['abertas' => 'inscricoes-abertas', '6' => 'novos', '1' => 'em-andamento', '3' => 'encerrado'];

    /** @return list<array{codigo:string, numero:int, fase:string}> concursos de todas as situações (código = trecho final do endereço) */
    public function listar(int $maxPaginas = 300): array
    {
        $todos = [];
        foreach (self::SITUACOES as $situacao => $fase) {
            for ($p = 1; $p <= $maxPaginas; $p++) {
                $antes = count($todos);
                foreach ($this->dom($this->get("/?situacao=$situacao&pg=$p"))->getElementsByTagName('a') as $a) {
                    $caminho = (string)parse_url((string)$a->getAttribute('href'), PHP_URL_PATH);
                    if (preg_match('#^/concurso/((\d+)-[a-z0-9-]+)$#', $caminho, $m)) $todos[$m[1]] ??= ['codigo' => $m[1], 'numero' => (int)$m[2], 'fase' => $fase];
                }
                if (count($todos) === $antes) break;   // página sem concursos novos (só os destaques): fim da lista
            }
        }
        return array_values($todos);
    }

    /** @return array{nome:string, arquivos:list<array{nome_arquivo:string, tipo:string, url:string, rotulo:string, data:?string}>} */
    public function concurso(string $codigo): array
    {
        $d = $this->dom($this->get('/concurso/' . rawurlencode($codigo)));
        $titulo = trim((string)preg_replace('/\s+/u', ' ', $d->getElementsByTagName('title')->item(0)?->textContent ?? ''));
        $nome = trim((string)preg_replace('/\s+[—–-]\s+Instituto Quadrix.*$/u', '', $titulo)) ?: $codigo;
        $arquivos = [];
        foreach ($d->getElementsByTagName('a') as $a) {
            $href = (string)$a->getAttribute('href');
            if (!preg_match('#^https://anexos(-r2|\.cdn)\.selecao\.net\.br/uploads/[^?\#]+\.(pdf|zip)$#i', $href)) continue;   // dois CDNs, conforme a época
            $rotulo = trim((string)preg_replace('/\s+/u', ' ', $a->textContent));
            if ($rotulo === '') continue;   // o ícone ao lado repete o mesmo link
            $nomeArq = basename((string)parse_url($href, PHP_URL_PATH));
            $data = preg_match('#(\d{2}/\d{2}/\d{4})\s*$#', $rotulo, $m) ? RegrasAcervo::data($m[1]) : null;
            $limpo = trim((string)preg_replace('#\s*\d{2}/\d{2}/\d{4}\s*$#', '', $rotulo));
            $arquivos[$nomeArq] ??= ['nome_arquivo' => $nomeArq, 'tipo' => RegrasAcervo::tipoQuadrix($limpo), 'url' => $href, 'rotulo' => $limpo, 'data' => $data];
        }
        return ['nome' => mb_substr($nome, 0, 300), 'arquivos' => array_values($arquivos)];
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

    private function get(string $caminho): string
    {
        $ch = curl_init(self::BASE . $caminho);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 40, CURLOPT_USERAGENT => self::AGENTE, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3]);
        $corpo = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($status !== 200 || !is_string($corpo)) throw new \RuntimeException("Quadrix respondeu $status em $caminho");
        usleep(700_000);   // gentil com o site
        return $corpo;
    }

    private function dom(string $html): \DOMDocument
    {
        $d = new \DOMDocument();
        libxml_use_internal_errors(true);
        $d->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();
        return $d;
    }
}
