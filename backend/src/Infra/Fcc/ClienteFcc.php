<?php
declare(strict_types=1);

namespace DizTudo\Infra\Fcc;

use DizTudo\Domain\RegrasAcervo;
use DizTudo\Infra\Oficial\ClienteOficial;
use DizTudo\Infra\Oficial\Http;

/**
 * Site de concursos da Fundação Carlos Chagas (concursosfcc.com.br). Quatro listas fixas (novos, inscrições abertas, em
 * andamento e "outra situação", que reúne os encerrados desde 2001), cada concurso em /concursos/{código}/index.html, com o
 * código formado pela sigla do órgão, um número de sequência e os dois últimos dígitos do ano (semef125 = SEMEF Manaus,
 * 2025). Os PDFs ficam em /concursos/{código}/*.pdf, quase sempre atrás do leitor de acessibilidade
 * (/rybena/web/index.html?file=...). A FCC publica editais, resultados e às vezes o "edital dos gabaritos", mas não deixa os
 * cadernos de prova na página pública (as provas continuam vindo do agregador). Sem robots.txt; o cliente se identifica e
 * espera entre as requisições.
 */
final class ClienteFcc implements ClienteOficial
{
    private const BASE = 'https://www.concursosfcc.com.br';
    private const LISTAS = ['concursoNovo.html' => 'novos', 'concursoInscricaoAberta.html' => 'inscricoes-abertas',
        'concursoAndamento.html' => 'em-andamento', 'concursoOutraSituacao.html' => 'encerrado'];

    /** @return array<string, array{nome:string, fase:string, ano:?int}> */
    public function listar(): array
    {
        $r = [];
        foreach (self::LISTAS as $pagina => $fase) {
            foreach (self::lerLista(Http::get(self::BASE . "/$pagina", 'FCC')) as $id => $nome) $r[$id] ??= ['nome' => $nome, 'fase' => $fase, 'ano' => self::ano($id)];
        }
        return $r;
    }

    /**
     * Lista de concursos: cada concurso tem dois links para a mesma página, um com o órgão e outro com os cargos
     * ("Diversos Cargos" não acrescenta nada). @return array<string, string> código => nome
     */
    public static function lerLista(string $html): array
    {
        $partes = [];
        foreach (Http::dom($html)->getElementsByTagName('a') as $a) {
            if (!preg_match('#(?:^|/)concursos/([a-z0-9]+)/index\.html$#i', (string)$a->getAttribute('href'), $m)) continue;
            $id = strtolower($m[1]);
            $partes[$id] ??= [];
            $texto = Http::texto($a);
            if ($texto !== '' && !in_array($texto, $partes[$id], true) && mb_strtoupper($texto) !== 'DIVERSOS CARGOS') $partes[$id][] = $texto;
        }
        return array_map(fn($p) => mb_substr(implode(' – ', $p), 0, 300), $partes);
    }

    /** Ano pelo código do concurso (semef125 → 2025, banes226 → 2026); null nos códigos fora do padrão. */
    public static function ano(string $id): ?int
    {
        if (!preg_match('/^[a-z][a-z0-9]{2,5}\d(\d{2})$/', $id, $m)) return null;   // a sigla pode ter número (trt4r125)
        $ano = 2000 + (int)$m[1];
        return $ano <= (int)date('Y') + 1 ? $ano : null;
    }

    public function arquivos(string $id): array
    {
        if (!preg_match('/^[a-z0-9]+$/', $id)) throw new \InvalidArgumentException("código inválido: $id");
        return self::lerConcurso(Http::get(self::BASE . "/concursos/$id/index.html", 'FCC'));
    }

    /** @return list<array{nome_arquivo:string, tipo:string, url:string, rotulo:string, data:?string}> */
    public static function lerConcurso(string $html): array
    {
        $r = [];
        foreach (Http::dom($html)->getElementsByTagName('a') as $a) {
            $url = self::urlDoArquivo(html_entity_decode((string)$a->getAttribute('href'), ENT_QUOTES | ENT_HTML5));
            if ($url === null) continue;
            $nome = rawurldecode(basename((string)parse_url($url, PHP_URL_PATH)));
            $rotulo = Http::texto($a);
            if ($rotulo === '') $rotulo = trim(str_replace('_', ' ', (string)preg_replace('/\.pdf$/i', '', $nome)));
            $r[$nome] ??= ['nome_arquivo' => $nome, 'tipo' => RegrasAcervo::tipoFcc($rotulo, $nome), 'url' => $url,
                'rotulo' => mb_substr($rotulo, 0, 300), 'data' => null];
        }
        return array_values($r);
    }

    /** Endereço do PDF num link da página: direto ou dentro do leitor de acessibilidade (?file=...). */
    public static function urlDoArquivo(string $href): ?string
    {
        if (preg_match('#[?&]file=([^&\#]+)#', $href, $m)) $href = rawurldecode($m[1]);
        if (str_starts_with($href, '/')) $href = self::BASE . $href;
        $href = (string)preg_replace('#^http://#i', 'https://', $href);
        return RegrasAcervo::urlPermitida($href) && preg_match('#^https://(www\.)?concursosfcc\.com\.br/#i', $href) ? $href : null;
    }

    public function atende(string $url): bool
    {
        return (bool)preg_match('#^https://(www\.)?concursosfcc\.com\.br/concursos/#i', $url);
    }

    public function baixar(string $url): array
    {
        if (!RegrasAcervo::urlPermitida($url)) throw new \RuntimeException('endereço fora do site permitido');
        return Http::baixar($url);
    }
}
