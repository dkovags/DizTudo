<?php
declare(strict_types=1);

namespace DizTudo\Infra\Fgv;

use DizTudo\Domain\RegrasAcervo;

/**
 * Leitura pública do portal de concursos da FGV (conhecimento.fgv.br/concursos): lista de concursos, páginas de cada
 * concurso (e de cada edital, quando o concurso tem vários) e os PDFs publicados nelas.
 */
final class ClienteFgv
{
    private const BASE = 'https://conhecimento.fgv.br';
    private const AGENTE = 'DizTudo/1.0 (estudo pessoal; kovags.com)';

    /** @return list<string> códigos (slugs) dos concursos, de todas as páginas da lista */
    public function listar(int $maxPaginas = 60): array
    {
        $todos = [];
        $semNovos = 0;
        for ($p = 0; $p < $maxPaginas && $semNovos < 2; $p++) {
            $antes = count($todos);
            foreach ($this->links($this->html('/concursos?page=' . $p)) as [$href]) {
                if (preg_match('#^/concursos/([a-z0-9_-]+)/?$#i', $href, $m) && $m[1] !== 'nosso-portfolio') $todos[$m[1]] = true;
            }
            $semNovos = count($todos) === $antes ? $semNovos + 1 : 0;
        }
        return array_keys($todos);
    }

    /**
     * @return array{nome:?string, situacao:?string, arquivos:list<array{nome_arquivo:string,descricao:string,rotulo:string,contexto:string,url:string}>}
     */
    public function detalhar(string $codigo): array
    {
        $html = $this->html('/concursos/' . rawurlencode($codigo));
        $doc = $this->dom($html);
        $nome = trim((string)($doc->getElementsByTagName('h1')->item(0)?->textContent ?? '')) ?: null;
        $situacao = preg_match('/\b(Realizado|Em andamento|Inscri[çc][õo]es abertas|Previsto)\b/u', strip_tags($html), $m) ? $m[1] : null;
        $paginas = [$html];
        foreach ($this->links($html) as [$href]) {
            if (preg_match('#^/concursos/' . preg_quote($codigo, '#') . '/[a-z0-9_-]+/?$#i', $href)) $paginas[] = $this->html($href);
        }
        $arquivos = [];
        foreach ($paginas as $h) {
            foreach ($this->pdfs($h) as $a) $arquivos[$a['nome_arquivo']] ??= $a;
        }
        return ['nome' => $nome, 'situacao' => $situacao, 'arquivos' => array_values($arquivos)];
    }

    /** @return list<array{nome_arquivo:string,descricao:string,rotulo:string,contexto:string,url:string}> */
    private function pdfs(string $html): array
    {
        $doc = $this->dom($html);
        $r = [];
        foreach ($doc->getElementsByTagName('a') as $a) {
            $href = (string)$a->getAttribute('href');
            if (!preg_match('/\.pdf$/i', parse_url($href, PHP_URL_PATH) ?? '')) continue;
            $url = str_starts_with($href, 'http') ? $href : self::BASE . (str_starts_with($href, '/') ? '' : '/') . $href;
            if (!RegrasAcervo::urlPermitida($url)) continue;
            $rotulo = self::limpo($a->textContent);
            $bloco = $a->parentNode;
            while ($bloco && !in_array(strtolower($bloco->nodeName), ['p', 'li', 'td', 'div'], true)) $bloco = $bloco->parentNode;
            $contexto = $bloco ? self::limpo(preg_replace('/\s+/', ' ', (string)$bloco->firstChild?->textContent)) : '';
            if ($contexto === $rotulo) $contexto = '';
            $nomeArq = rawurldecode(basename((string)parse_url($url, PHP_URL_PATH)));
            $r[] = ['nome_arquivo' => $nomeArq, 'rotulo' => $rotulo, 'contexto' => mb_substr($contexto, 0, 120), 'url' => $url,
                'descricao' => mb_substr(trim(($contexto !== '' ? $contexto . ' – ' : '') . $rotulo . (preg_match('/^tipo\s*\d/i', $rotulo) ? ' – ' . pathinfo($nomeArq, PATHINFO_FILENAME) : '')), 0, 500)];
        }
        return $r;
    }

    /** @return list<array{0:string,1:string}> href relativo ao site e texto */
    private function links(string $html): array
    {
        $r = [];
        foreach ($this->dom($html)->getElementsByTagName('a') as $a) {
            $h = (string)$a->getAttribute('href');
            $h = preg_replace('#^https://conhecimento\.fgv\.br#', '', explode('#', explode('?', $h)[0])[0]);
            $r[] = [$h, self::limpo($a->textContent)];
        }
        return $r;
    }

    private static function limpo(string $s): string
    {
        return trim((string)preg_replace('/\s+/u', ' ', str_replace(["\u{00BB}", "\u{00A0}"], ' ', $s)));
    }

    private function dom(string $html): \DOMDocument
    {
        $d = new \DOMDocument();
        libxml_use_internal_errors(true);
        $d->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();
        return $d;
    }

    private function html(string $caminho): string
    {
        $ch = curl_init(self::BASE . $caminho);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 40, CURLOPT_USERAGENT => self::AGENTE, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3]);
        $corpo = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($status !== 200 || !is_string($corpo)) throw new \RuntimeException("portal da FGV respondeu $status em $caminho");
        usleep(300_000);   // gentil com o site
        return $corpo;
    }

    /** Baixa um PDF (só do portal da FGV). */
    public function baixar(string $url, int $maxBytes = 60_000_000): array
    {
        if (!RegrasAcervo::urlPermitida($url)) throw new \RuntimeException('endereço fora do site da banca');
        $ch = curl_init($url);
        $buf = '';
        curl_setopt_array($ch, [CURLOPT_TIMEOUT => 120, CURLOPT_USERAGENT => self::AGENTE, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_WRITEFUNCTION => function ($ch, $d) use (&$buf, $maxBytes) { $buf .= $d; return strlen($buf) > $maxBytes ? 0 : strlen($d); }]);
        curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($status !== 200) throw new \RuntimeException("download falhou ($status)");
        return ['bytes' => $buf, 'tipo' => null];
    }
}
