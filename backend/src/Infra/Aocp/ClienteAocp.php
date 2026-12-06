<?php
declare(strict_types=1);

namespace DizTudo\Infra\Aocp;

use DizTudo\Domain\RegrasAcervo;
use DizTudo\Infra\Oficial\ClienteOficial;
use DizTudo\Infra\Oficial\ComDadosDoConcurso;
use DizTudo\Infra\Oficial\Http;

/**
 * Site do Instituto AOCP (institutoaocp.org.br, sem robots.txt). As listas por situação (/concursos/status/...) mostram os
 * concursos mais recentes; cada concurso tem uma API pública com todas as publicações
 * (link.institutoaocp.org.br/api/concursos/{id}: nome, status, datas de inscrição e publicações "dd/mm/aaaa - rótulo" com
 * os PDFs em arquivos-site.institutoaocp.org.br). Os números são sequenciais: a lista percorre do maior até o 1.
 */
final class ClienteAocp implements ClienteOficial, ComDadosDoConcurso
{
    private const SITE = 'https://www.institutoaocp.org.br';
    private const API = 'https://link.institutoaocp.org.br/api/concursos/';
    private const SITUACOES = ['novos', 'inscricoes-abertas', 'em-andamento', 'resultados-disponiveis', 'finalizados'];

    public function listar(): array
    {
        $maior = 0;
        foreach (self::SITUACOES as $s) {
            try { $maior = max($maior, self::maiorNumero(Http::get(self::SITE . "/concursos/status/$s", 'AOCP'))); } catch (\Throwable) {}
        }
        if ($maior === 0) throw new \RuntimeException('AOCP: nenhuma lista de concursos lida');
        $r = [];
        for ($id = $maior + 5; $id >= 1; $id--) $r[(string)$id] = ['nome' => '', 'fase' => 'encerrado'];
        return $r;
    }

    public static function maiorNumero(string $html): int
    {
        preg_match_all('#href="/concursos/(\d+)"#', $html, $m);
        return $m[1] ? max(array_map('intval', $m[1])) : 0;
    }

    public function concurso(string $id): ?array
    {
        try { $json = Http::get(self::API . (int)$id, 'AOCP'); } catch (\RuntimeException $e) {
            if (str_contains($e->getMessage(), 'respondeu 404')) return null;
            throw $e;
        }
        return self::lerConcurso($json);
    }

    public static function lerConcurso(string $json): ?array
    {
        $d = json_decode($json, true);
        $c = is_array($d) && array_is_list($d) ? ($d[0] ?? null) : $d;
        if (!is_array($c) || empty($c['nome'])) return null;
        $arquivos = [];
        foreach ((array)($c['publicacoes'] ?? []) as $p) {
            $url = (string)($p['url'] ?? '');
            if (!preg_match('#^https://arquivos-site\.institutoaocp\.org\.br/[^?\#]+\.pdf$#i', $url)) continue;
            $texto = trim((string)preg_replace('/\s+/u', ' ', (string)($p['nome'] ?? '')));
            $data = null;
            if (preg_match('#^(\d{2}/\d{2}/\d{4})\s*-\s*(.*)$#u', $texto, $t)) { $data = RegrasAcervo::data($t[1]); $texto = $t[2]; }
            $nome = basename((string)parse_url($url, PHP_URL_PATH));
            $arquivos[$nome] ??= ['nome_arquivo' => $nome, 'tipo' => RegrasAcervo::tipoAocp($texto), 'url' => $url, 'rotulo' => mb_substr($texto, 0, 300), 'data' => $data];
        }
        $inicio = (string)($c['dataInicioInscricao'] ?? '');
        $fase = match ((string)($c['status'] ?? '')) {
            'finalizado', 'resultado' => 'encerrado',
            'inscricoes-abertas', 'inscricao' => 'inscricoes-abertas',
            'novo' => 'novos',
            default => 'em-andamento',
        };
        return ['nome' => mb_substr(trim((string)$c['nome']), 0, 300), 'fase' => $fase,
            'ano' => preg_match('/^(\d{4})-/', $inicio, $m) ? (int)$m[1] : null, 'arquivos' => array_values($arquivos)];
    }

    public function arquivos(string $id): array
    {
        return $this->concurso($id)['arquivos'] ?? [];
    }

    public function atende(string $url): bool
    {
        return str_starts_with($url, 'https://arquivos-site.institutoaocp.org.br/');
    }

    public function baixar(string $url): array
    {
        if (!RegrasAcervo::urlPermitida($url)) throw new \RuntimeException('endereço fora do site permitido');
        return Http::baixar($url);
    }
}
