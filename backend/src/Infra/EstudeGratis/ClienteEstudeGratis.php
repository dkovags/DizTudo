<?php
declare(strict_types=1);

namespace DizTudo\Infra\EstudeGratis;

use DizTudo\Domain\RegrasAcervo;

/**
 * Leitura do agregador Estude Grátis (estudegratis.com.br/provas), que republica provas, gabaritos e editais de bancas
 * que não os deixam públicos (como a FCC). O robots.txt do site libera as páginas e os arquivos públicos; o cliente
 * se identifica e espera entre as requisições.
 */
final class ClienteEstudeGratis
{
    private const BASE = 'https://www.estudegratis.com.br';
    private const AGENTE = 'DizTudo/1.0 (estudo pessoal; kovags.com)';

    /** @return list<array{slug:string, titulo:string, ano:?int}> provas da banca, de todas as páginas da lista */
    public function listar(string $tag, int $maxPaginas = 200): array
    {
        $todas = [];
        for ($p = 1; $p <= $maxPaginas; $p++) {
            $caminho = $p === 1 ? '/provas?tag=' . rawurlencode($tag) : "/provas/pagina/$p?tag=" . rawurlencode($tag);
            $antes = count($todas);
            foreach ($this->dom($this->get($caminho))->getElementsByTagName('a') as $a) {
                $href = (string)parse_url((string)$a->getAttribute('href'), PHP_URL_PATH);
                if (!preg_match('#^/provas/((?!pagina)[a-z0-9-]+)$#', $href, $m)) continue;
                $texto = trim((string)preg_replace('/\s+/u', ' ', $a->textContent));
                if (!preg_match('/^(\d{4})\s+((?:Prova|Gabarito|Edital)\s*)+(.*)$/u', $texto, $t)) continue;
                $titulo = trim(preg_split('/\s+(Prova anterior|Prova .* do Concurso)/u', $t[3])[0]);
                $todas[$m[1]] ??= ['slug' => $m[1], 'titulo' => mb_substr($titulo, 0, 300), 'ano' => (int)$t[1]];
            }
            if (count($todas) === $antes) break;   // página sem provas novas: fim da lista
        }
        return array_values($todas);
    }

    /** @return list<array{nome_arquivo:string, tipo:string, url:string, rotulo:string}> PDFs da página da prova */
    public function arquivos(string $slug): array
    {
        $r = [];
        foreach ($this->dom($this->get('/provas/' . rawurlencode($slug)))->getElementsByTagName('a') as $a) {
            $href = (string)$a->getAttribute('href');
            if (!preg_match('#^https://www\.estudegratis\.com\.br/images/provas/[^?\#]+\.pdf$#i', $href)) continue;
            $nome = basename((string)parse_url($href, PHP_URL_PATH));
            $tipo = RegrasAcervo::tipoAgregador($nome);
            $r[$nome] ??= ['nome_arquivo' => $nome, 'tipo' => $tipo, 'url' => $href, 'rotulo' => trim($a->textContent)];
        }
        return array_values($r);
    }

    public function baixar(string $url, int $maxBytes = 60_000_000): array
    {
        if (!RegrasAcervo::urlPermitida($url)) throw new \RuntimeException('endereço fora do site permitido');
        $ch = curl_init($url);
        $buf = '';
        curl_setopt_array($ch, [CURLOPT_TIMEOUT => 120, CURLOPT_USERAGENT => self::AGENTE, CURLOPT_FOLLOWLOCATION => false,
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
        if ($status !== 200 || !is_string($corpo)) throw new \RuntimeException("Estude Grátis respondeu $status em $caminho");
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
