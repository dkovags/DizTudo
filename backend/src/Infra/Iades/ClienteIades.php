<?php
declare(strict_types=1);

namespace DizTudo\Infra\Iades;

use DizTudo\Domain\RegrasAcervo;
use DizTudo\Infra\Oficial\ClienteOficial;
use DizTudo\Infra\Oficial\ComIdInstavel;
use DizTudo\Infra\Oficial\Http;

/**
 * Site do IADES (iades.com.br/inscricao): listas de concursos novos, em andamento e encerrados (desde 2013) em
 * /inscricao/?v=..., cada concurso em ProcessoSeletivo.aspx?id=..., com os arquivos em /inscricao/upload/{n}/{data}.pdf e
 * rótulos "dd/mm/aaaa - descrição". O robots.txt libera o site para leitura geral (fecha só robôs de treinamento de IA).
 * O id de ProcessoSeletivo.aspx muda a cada leitura da lista; o que não muda é o número da pasta dos arquivos do concurso
 * ({n} em /inscricao/upload/{n}/), e é dele que sai o código do evento.
 */
final class ClienteIades implements ClienteOficial, ComIdInstavel
{
    private const BASE = 'https://iades.com.br';
    private const LISTAS = ['novo' => 'novos', 'andamento' => 'em-andamento', 'encerrado' => 'encerrado'];

    public function listar(): array
    {
        $r = [];
        foreach (self::LISTAS as $v => $fase) {
            foreach (self::lerLista(Http::get(self::BASE . "/inscricao/?v=$v", 'IADES')) as $id => $nome) $r[$id] ??= ['nome' => $nome, 'fase' => $fase];
        }
        return $r;
    }

    /** @return array<string, string> id => nome */
    public static function lerLista(string $html): array
    {
        $r = [];
        foreach (Http::dom($html)->getElementsByTagName('a') as $a) {
            if (!preg_match('#ProcessoSeletivo\.aspx\?id=([0-9a-z]+)#i', (string)$a->getAttribute('href'), $m)) continue;
            $nome = Http::texto($a);
            if (!isset($r[$m[1]]) || ($r[$m[1]] === '' && $nome !== '')) $r[$m[1]] = mb_substr($nome, 0, 300);
        }
        return $r;
    }

    public function arquivos(string $id): array
    {
        return self::lerConcurso(Http::get(self::BASE . '/inscricao/ProcessoSeletivo.aspx?id=' . rawurlencode($id), 'IADES'));
    }

    public static function lerConcurso(string $html): array
    {
        $r = [];
        foreach (Http::dom($html)->getElementsByTagName('a') as $a) {
            $href = (string)$a->getAttribute('href');
            if (!preg_match('#^(?:https?://(?:www\.)?iades\.com\.br)?(/inscricao/upload/\d+/[^?\#]+\.pdf)$#i', $href, $m)) continue;
            $texto = Http::texto($a);
            $data = null;
            if (preg_match('#^(\d{2}/\d{2}/\d{4})\s*-\s*(.*)$#u', $texto, $t)) { $data = RegrasAcervo::data($t[1]); $texto = $t[2]; }
            $url = 'https://www.iades.com.br' . $m[1];
            $nome = basename($m[1]);
            $r[$nome] ??= ['nome_arquivo' => $nome, 'tipo' => RegrasAcervo::tipoIades($texto), 'url' => $url, 'rotulo' => mb_substr(rtrim($texto, '. '), 0, 300), 'data' => $data];
        }
        $r = array_values($r);
        // o edital de abertura não traz a palavra "abertura": é o edital normativo mais antigo do concurso
        $editais = array_filter($r, fn($a) => $a['tipo'] === 'edital_outro' && RegrasAcervo::editalNormativoIades($a['rotulo']));
        if ($editais) {
            usort($editais, fn($x, $y) => strcmp((string)$x['data'], (string)$y['data']));
            $primeiro = reset($editais)['nome_arquivo'];
            foreach ($r as $i => $a) if ($a['nome_arquivo'] === $primeiro) $r[$i]['tipo'] = 'edital_abertura';
        }
        return $r;
    }

    public function chaveDaLista(string $nome): ?string
    {
        $n = mb_strtolower(trim((string)preg_replace('/\s+/u', ' ', $nome)));
        return $n === '' ? null : 'nome-' . substr(sha1($n), 0, 16);
    }

    /** A pasta dos arquivos do concurso; se a página trouxer arquivos de mais de uma, a que tem mais arquivos. */
    public function idEstavel(array $arquivos): ?string
    {
        $pastas = [];
        foreach ($arquivos as $a) {
            if (preg_match('#/inscricao/upload/(\d+)/#i', (string)($a['url'] ?? ''), $m)) $pastas[$m[1]] = ($pastas[$m[1]] ?? 0) + 1;
        }
        if (!$pastas) return null;
        $maior = max($pastas);
        $empate = array_map('intval', array_keys(array_filter($pastas, fn($q) => $q === $maior)));
        return (string)min($empate);
    }

    public function atende(string $url): bool
    {
        return (bool)preg_match('#^https://(www\.)?iades\.com\.br/inscricao/upload/#i', $url);
    }

    public function baixar(string $url): array
    {
        if (!RegrasAcervo::urlPermitida($url)) throw new \RuntimeException('endereço fora do site permitido');
        return Http::baixar($url);
    }
}
