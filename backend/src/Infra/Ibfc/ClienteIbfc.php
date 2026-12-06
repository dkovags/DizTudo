<?php
declare(strict_types=1);

namespace DizTudo\Infra\Ibfc;

use DizTudo\Domain\RegrasAcervo;

/**
 * Leitura do portal de concursos do IBFC (ibfc.selecao.net.br, a mesma plataforma da Quadrix). Os concursos ficam em
 * /index/{1,2,3}/?pg=N&pp=20 (inscrições abertas, em andamento, finalizados) e cada um em /informacoes/{id}/, com os anexos em anexos-r2.selecao.net.br ou
 * anexos.cdn.selecao.net.br. Os concursos anteriores a 2023 aparecem sem anexos (vêm do agregador). O robots.txt do portal
 * só fecha /admin, /painel e /uploads do próprio portal; o cliente se identifica e espera entre as requisições.
 */
final class ClienteIbfc
{
    private const BASE = 'https://ibfc.selecao.net.br';
    private const AGENTE = 'DizTudo/1.0 (estudo pessoal; kovags.com)';

    /** Listas do portal e a fase correspondente no acervo: 1 inscrições abertas, 2 em andamento, 3 finalizados. */
    private const LISTAS = [1 => 'inscricoes-abertas', 2 => 'em-andamento', 3 => 'encerrado'];

    /** @return array<int, array{fase:string, nome:string}> número do concurso => fase e nome mostrado na lista */
    public function listar(int $maxPaginas = 100): array
    {
        $ids = [];
        foreach (self::LISTAS as $lista => $fase) {
            for ($p = 1; $p <= $maxPaginas; $p++) {
                $antes = count($ids);
                foreach (self::dom($this->get("/index/$lista/?&ord=&dir=&pg=$p&q=&pp=20"))->getElementsByTagName('a') as $a) {
                    if (!preg_match('#/informacoes/(\d+)/#', (string)$a->getAttribute('href'), $m)) continue;
                    $nome = trim((string)preg_replace('/\s+/u', ' ', $a->textContent));
                    if (!isset($ids[(int)$m[1]])) $ids[(int)$m[1]] = ['fase' => $fase, 'nome' => mb_substr($nome, 0, 300)];
                    elseif ($ids[(int)$m[1]]['nome'] === '' && $nome !== '') $ids[(int)$m[1]]['nome'] = mb_substr($nome, 0, 300);
                }
                if (count($ids) === $antes) break;   // página sem concursos novos: fim da lista
            }
        }
        return $ids;
    }

    /** @return array{nome:string, arquivos:list<array{nome_arquivo:string, tipo:string, url:string, rotulo:string, data:?string}>} */
    public function concurso(int $id): array
    {
        return self::lerConcurso($this->get("/informacoes/$id/"), $id);
    }

    /** Lê a página de um concurso (separado da rede para os testes). */
    public static function lerConcurso(string $html, int $id): array
    {
        $d = self::dom($html);
        $partes = [];
        foreach ($d->getElementsByTagName('h5') as $h) {
            $t = trim((string)preg_replace('/\s+/u', ' ', $h->textContent));
            if ($t !== '' && !in_array($t, $partes, true)) $partes[] = $t;
        }
        $nome = implode(' – ', array_slice($partes, 0, 3));
        $arquivos = [];
        foreach ($d->getElementsByTagName('a') as $a) {
            $href = (string)$a->getAttribute('href');
            if (!preg_match('#^https://anexos(-r2|\.cdn)\.selecao\.net\.br/uploads/[^?\#]+$#i', $href)) continue;
            $rotulo = trim((string)preg_replace('/\s+/u', ' ', $a->textContent));
            if ($rotulo === '') continue;   // o ícone de acessibilidade ao lado repete o mesmo link
            $data = preg_match('#(\d{2}/\d{2}/\d{4})\s*$#', $rotulo, $m) ? RegrasAcervo::data($m[1]) : null;
            $limpo = trim((string)preg_replace('#\s*\d{2}/\d{2}/\d{4}\s*$#', '', $rotulo));
            $nomeArq = basename((string)parse_url($href, PHP_URL_PATH));
            if (!preg_match('/\.[a-z0-9]{2,4}$/i', $nomeArq)) $nomeArq .= '.pdf';   // anexos antigos vêm sem extensão
            $arquivos[$nomeArq] ??= ['nome_arquivo' => $nomeArq, 'tipo' => RegrasAcervo::tipoIbfc($limpo), 'url' => $href, 'rotulo' => mb_substr($limpo, 0, 300), 'data' => $data];
        }
        return ['nome' => mb_substr($nome, 0, 300), 'arquivos' => array_values($arquivos)];
    }

    private function get(string $caminho): string
    {
        $ch = curl_init(self::BASE . $caminho);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 40, CURLOPT_USERAGENT => self::AGENTE, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3]);
        $corpo = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($status !== 200 || !is_string($corpo)) throw new \RuntimeException("IBFC respondeu $status em $caminho");
        usleep(700_000);
        return $corpo;
    }

    private static function dom(string $html): \DOMDocument
    {
        // o portal mistura páginas em UTF-8 e em ISO-8859-1, nem sempre com a declaração certa
        if (!mb_check_encoding($html, 'UTF-8')) $html = mb_convert_encoding($html, 'UTF-8', 'ISO-8859-1');
        // acentos como entidades numéricas: a leitura não depende da codificação que a página declara
        $html = mb_encode_numericentity($html, [0x80, 0x10FFFF, 0, 0x1FFFFF], 'UTF-8');
        $d = new \DOMDocument();
        libxml_use_internal_errors(true);
        $d->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();
        return $d;
    }
}
