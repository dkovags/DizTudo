<?php
declare(strict_types=1);

namespace DizTudo\Infra\Ibgp;

use DizTudo\Domain\RegrasAcervo;
use DizTudo\Infra\Oficial\ClienteOficial;
use DizTudo\Infra\Oficial\Http;

/**
 * Site do IBGP (novo.ibgpconcursos.com.br, sem robots.txt): todos os concursos na página inicial, cada um em
 * concurso.jsp?cod=N, com os arquivos agrupados em seções (EDITAL, COMUNICADOS, RESULTADOS, GABARITO, PROVAS, TÍTULOS...).
 * Os arquivos ficam em arquivos1.ibgpconcursos.com.br/site/anexos/{cod}/ ou passam por rest/concurso/download/...?file=.
 * O tipo de cada arquivo sai da seção e do nome do arquivo.
 */
final class ClienteIbgp implements ClienteOficial
{
    private const BASE = 'https://novo.ibgpconcursos.com.br';
    /** Se a página inicial não trouxer a lista (montada no navegador), percorre os códigos até este número. */
    private const MAIOR_CODIGO = 900;

    public function listar(): array
    {
        $r = [];
        foreach (self::lerLista(Http::get(self::BASE . '/index.jsp', 'IBGP')) as $cod => $c) $r[(string)$cod] = $c;
        if (count($r) < 50) {
            for ($cod = self::MAIOR_CODIGO; $cod >= 1; $cod--) $r[(string)$cod] ??= ['nome' => '', 'fase' => 'encerrado'];
        }
        return $r;
    }

    /** @return array<int, array{nome:string, fase:string}> */
    public static function lerLista(string $html): array
    {
        $r = [];
        foreach (Http::dom($html)->getElementsByTagName('a') as $a) {
            if (!preg_match('#concurso\.jsp\?cod=(\d+)#', (string)$a->getAttribute('href'), $m)) continue;
            $cartao = $a->parentNode?->parentNode ?? $a;
            $texto = Http::texto($cartao);
            $fase = match (true) {
                (bool)preg_match('/\bABERTO\b/u', $texto) => 'inscricoes-abertas',
                (bool)preg_match('/EM BREVE/u', $texto) => 'novos',
                (bool)preg_match('/HOMOLOGAD|ENCERRAD/u', $texto) => 'encerrado',
                default => 'em-andamento',
            };
            $nome = trim((string)preg_replace('/\s*SAIBA MAIS\s*$/u', '', $texto));
            $r[(int)$m[1]] ??= ['nome' => mb_substr($nome, 0, 300), 'fase' => $fase];
        }
        return $r;
    }

    public function arquivos(string $id): array
    {
        return self::lerConcurso(Http::get(self::BASE . '/concurso.jsp?cod=' . (int)$id, 'IBGP'));
    }

    public static function lerConcurso(string $html): array
    {
        $r = [];
        $secao = '';
        foreach (Http::dom($html)->getElementsByTagName('a') as $a) {
            $href = (string)$a->getAttribute('href');
            if (str_starts_with($href, '#collapse')) { $secao = mb_strtoupper(Http::texto($a)); continue; }
            $url = self::endereco($href);
            if ($url === null) continue;
            $nome = rawurldecode(basename((string)parse_url($url, PHP_URL_PATH)));
            // o rótulo fica na linha do link ("dd/mm/aaaa RÓTULO"); sem ele, o nome do arquivo
            $linha = $a->parentNode?->parentNode;
            $texto = $linha ? Http::texto($linha) : '';
            $data = preg_match('#(\d{2}/\d{2}/\d{4})#', $texto, $m) ? RegrasAcervo::data($m[1]) : null;
            $rotulo = trim((string)preg_replace('#\d{2}/\d{2}/\d{4}#', '', $texto)) ?: (string)preg_replace('/\.pdf$/i', '', $nome);
            $r[$url] ??= ['nome_arquivo' => self::nomeArquivo($url), 'tipo' => RegrasAcervo::tipoIbgp($secao, $rotulo . ' ' . $nome), 'url' => $url,
                'rotulo' => mb_substr($rotulo, 0, 300), 'data' => $data];
        }
        $r = array_values($r);
        // edital de abertura: o primeiro edital da seção EDITAL que não é anexo nem retificação
        foreach ($r as $i => $a) if ($a['tipo'] === 'edital_abertura') { foreach ($r as $j => $b) if ($j > $i && $b['tipo'] === 'edital_abertura') $r[$j]['tipo'] = 'edital_outro'; break; }
        return $r;
    }

    /** Endereço completo do arquivo, ou null se o link não é um arquivo publicado. */
    public static function endereco(string $href): ?string
    {
        if (preg_match('#^https://arquivos\d*\.ibgpconcursos\.com\.br/site/anexos/\d+/[^?\#]+\.pdf$#i', $href)) return str_replace(' ', '%20', $href);
        if (preg_match('#^(?:/|https://novo\.ibgpconcursos\.com\.br/)?rest/concurso/download/[a-z]+/\d+/\?file=(site/anexos/\d+/[^\#]+\.pdf)$#i', $href, $m)) {
            return 'https://arquivos1.ibgpconcursos.com.br/' . str_replace(' ', '%20', $m[1]);
        }
        return null;
    }

    /** Nome do arquivo no acervo: o código do concurso e o nome publicado, sem espaços. */
    private static function nomeArquivo(string $url): string
    {
        preg_match('#/anexos/(\d+)/([^/]+)$#', $url, $m);
        $nome = (string)preg_replace('/[^A-Za-z0-9._-]+/', '_', iconv('UTF-8', 'ASCII//TRANSLIT', rawurldecode($m[2] ?? 'arquivo.pdf')) ?: 'arquivo.pdf');
        return mb_substr(($m[1] ?? '') . '_' . trim($nome, '_'), 0, 180);
    }

    public function atende(string $url): bool
    {
        return (bool)preg_match('#^https://arquivos\d*\.ibgpconcursos\.com\.br/#i', $url);
    }

    public function baixar(string $url): array
    {
        if (!RegrasAcervo::urlPermitida($url)) throw new \RuntimeException('endereço fora do site permitido');
        return Http::baixar($url);
    }
}
