<?php
declare(strict_types=1);

namespace DizTudo\Infra\Fundatec;

use DizTudo\Domain\RegrasAcervo;
use DizTudo\Infra\Oficial\ClienteOficial;
use DizTudo\Infra\Oficial\Http;

/**
 * Site da Fundatec (fundatec.org.br/portal/concursos; o robots.txt responde 403, sem regras). Listas de concursos abertos,
 * próximos, em andamento e encerrados, com index_concursos.php?concurso=N. Por concurso:
 * - publicacoes_v2.php?concurso=N: todas as publicações, "dd/mm/aaaa" seguida do título, com o PDF em
 *   concursos-publicacoes.s3.amazonaws.com/{N}/publico/... dentro de javascript:janelagrande('...');
 * - provas_anteriores.php?concurso=N: uma opção por cargo no campo nome_prova; o PDF sai de um POST público para
 *   provas_anteriores_action.php. No acervo, a prova fica como provas_anteriores_action.php#nome_prova={arquivo}.
 */
final class ClienteFundatec implements ClienteOficial
{
    private const BASE = 'https://www.fundatec.org.br/portal/concursos/';
    private const LISTAS = ['concursos_abertos.php' => 'inscricoes-abertas', 'concursos_proximos.php' => 'novos',
        'concursos_andamento.php' => 'em-andamento', 'concursos_encerrados.php' => 'encerrado'];
    public const PROVA = 'https://www.fundatec.org.br/portal/concursos/provas_anteriores_action.php#nome_prova=';

    public function listar(): array
    {
        $r = [];
        foreach (self::LISTAS as $pagina => $fase) {
            foreach (self::lerLista(Http::get(self::BASE . $pagina, 'Fundatec')) as $id => $nome) $r[(string)$id] ??= ['nome' => $nome, 'fase' => $fase];
        }
        return $r;
    }

    /** @return array<int, string> */
    public static function lerLista(string $html): array
    {
        $r = [];
        foreach (Http::dom($html)->getElementsByTagName('a') as $a) {
            if (!preg_match('#index_concursos\.php\?concurso=(\d+)#', (string)$a->getAttribute('href'), $m)) continue;
            $nome = Http::texto($a);
            if (!isset($r[(int)$m[1]]) || ($r[(int)$m[1]] === '' && $nome !== '')) $r[(int)$m[1]] = mb_substr($nome, 0, 300);
        }
        return $r;
    }

    public function arquivos(string $id): array
    {
        $n = (int)$id;
        $pub = self::lerPublicacoes(Http::get(self::BASE . "publicacoes_v2.php?concurso=$n", 'Fundatec'));
        $provas = self::lerProvas(Http::get(self::BASE . "provas_anteriores.php?concurso=$n", 'Fundatec'));
        // as provas não têm data própria: a da publicação "Acesso às Provas", ou a do gabarito preliminar
        $dataProva = null;
        foreach ($pub as $p) if ($p['tipo'] === 'gabarito_preliminar' || preg_match('/PROVAS? .*APLICADAS?/iu', $p['rotulo'])) $dataProva ??= $p['data'];
        foreach ($provas as $i => $p) $provas[$i]['data'] = $dataProva;
        return array_merge($pub, $provas);
    }

    /** @return list<array{nome_arquivo:string, tipo:string, url:string, rotulo:string, data:?string}> */
    public static function lerPublicacoes(string $html): array
    {
        $r = [];
        $data = null;
        $x = new \DOMXPath(Http::dom($html));
        foreach ($x->query('//a | //text()[normalize-space()]') as $n) {
            if ($n instanceof \DOMText) {
                if (preg_match('#^\s*(\d{2}/\d{2}/\d{4})\s*$#', $n->textContent, $m)) $data = RegrasAcervo::data($m[1]);
                continue;
            }
            /** @var \DOMElement $n */
            if (!preg_match("#(https://concursos-publicacoes\.s3\.amazonaws\.com/\d+/publico/[^'?\#]+\.pdf)#i", (string)$n->getAttribute('href'), $m)) continue;
            $rotulo = Http::texto($n);
            $nome = basename($m[1]);
            $r[$nome] ??= ['nome_arquivo' => $nome, 'tipo' => RegrasAcervo::tipoFundatec($rotulo), 'url' => $m[1], 'rotulo' => mb_substr($rotulo, 0, 300), 'data' => $data];
        }
        return array_values($r);
    }

    /** @return list<array{nome_arquivo:string, tipo:string, url:string, rotulo:string, data:?string}> */
    public static function lerProvas(string $html): array
    {
        $r = [];
        $x = new \DOMXPath(Http::dom($html));
        foreach ($x->query('//select[@name="nome_prova"]/option') as $o) {
            /** @var \DOMElement $o */
            $v = trim((string)$o->getAttribute('value'));
            if (!preg_match('/^[\w.\-]+\.pdf$/i', $v)) continue;
            $cargo = Http::texto($o);
            $r[$v] ??= ['nome_arquivo' => $v, 'tipo' => 'prova_objetiva', 'url' => self::PROVA . rawurlencode($v), 'rotulo' => mb_substr("Prova – $cargo", 0, 300), 'data' => null];
        }
        return array_values($r);
    }

    public function atende(string $url): bool
    {
        return str_starts_with($url, 'https://concursos-publicacoes.s3.amazonaws.com/') || str_starts_with($url, self::PROVA);
    }

    public function baixar(string $url): array
    {
        if (!RegrasAcervo::urlPermitida($url)) throw new \RuntimeException('endereço fora do site permitido');
        if (!str_starts_with($url, self::PROVA)) return Http::baixar($url);
        // prova: o mesmo POST do formulário público do site (o parâmetro "has" é a hora do pedido)
        $arquivo = rawurldecode(substr($url, strlen(self::PROVA)));
        $ch = curl_init(strtok($url, '#') . '?has=' . date('HisYmd'));
        $buf = '';
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query(['nome_prova' => $arquivo]), CURLOPT_TIMEOUT => 120,
            CURLOPT_USERAGENT => Http::AGENTE, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 2,
            CURLOPT_WRITEFUNCTION => function ($ch, $d) use (&$buf) { $buf .= $d; return strlen($buf) > 60_000_000 ? 0 : strlen($d); }]);
        curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($status !== 200) throw new \RuntimeException("download falhou ($status)");
        usleep(700_000);
        return ['bytes' => $buf, 'tipo' => null];
    }
}
