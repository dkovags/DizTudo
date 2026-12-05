<?php
declare(strict_types=1);

namespace DizTudo\Application;

use DizTudo\Domain\RegrasAcervo;
use DizTudo\Infra\Armazenamento\ClienteS3;
use DizTudo\Infra\Cebraspe\ClienteCebraspe;
use DizTudo\Infra\EstudeGratis\ClienteEstudeGratis;
use DizTudo\Infra\Fgv\ClienteFgv;
use DizTudo\Infra\Pdf\ExtratorPdf;
use DizTudo\Repository\AcervoRepository;

/**
 * Acervo de provas da Cebraspe: copia o catálogo oficial (concursos e arquivos) e extrai, aos poucos,
 * o texto dos cadernos de prova objetiva e dos gabaritos. Roda pelo cron do servidor (bin/acervo.php).
 */
final class AcervoService
{
    public const FASES = ['encerrado', 'em-andamento', 'inscricoes-abertas', 'novos'];

    public function __construct(
        private readonly ClienteCebraspe $banca,
        private readonly AcervoRepository $acervo,
        private readonly ExtratorPdf $pdf,
        /** @var array<string,ClienteS3> armazenamento por banca (cada projeto do Neon guarda até 5 GB no plano gratuito) */
        private readonly array $armazenamentos = [],
        private readonly ?ClienteFgv $fgv = null,
        private readonly ?ClienteEstudeGratis $agregador = null,
        private readonly int $limiteBytes = 4_700_000_000,
    ) {
    }

    /** @return array{eventos:int, arquivos:int, falhas:list<string>} */
    public function sincronizarCatalogo(callable $log, int $limiteSegundos = 3000, bool $retomar = true): array
    {
        $inicio = time();
        $eventos = 0;
        $arquivos = 0;
        $falhas = [];
        $recentes = $retomar ? $this->acervo->atualizadosDesde(20, 'cebraspe') : [];
        foreach (self::FASES as $fase) {
            foreach ($this->banca->listar($fase) as $resumo) {
                if (time() - $inicio > $limiteSegundos) { $falhas[] = 'tempo esgotado'; break 2; }
                $codigo = (string)($resumo['eventoURL'] ?? '');
                if ($codigo === '' || isset($recentes[$codigo])) continue;
                try {
                    try { $d = $this->banca->detalhar($codigo) ?? $resumo; }
                    catch (\RuntimeException $e) { $d = $resumo; }   // a API da banca falha em alguns concursos antigos; vale o resumo da lista
                    $lista = [];
                    $fontes = [[$d['arquivosGabarito'] ?? [], false], [$d['arquivosEdital'] ?? [], true]];
                    foreach ($fontes as [$arquivosFonte, $ehEdital]) {
                        foreach ($arquivosFonte as $a) {
                            $nome = (string)($a['nomeArquivo'] ?? '');
                            if ($nome === '' || isset($lista[$nome])) continue;
                            $desc = (string)($a['descricaoArquivo'] ?? '');
                            $tipo = $ehEdital ? RegrasAcervo::tipoEdital($desc) : RegrasAcervo::tipo($desc);
                            $lista[$nome] = ['nome_arquivo' => $nome, 'descricao' => $desc, 'tipo' => $tipo,
                                'data_arquivo' => RegrasAcervo::data($a['dataArquivo'] ?? null), 'url' => RegrasAcervo::url($codigo, $nome)]
                                + RegrasAcervo::statusInicial($tipo, $nome);
                        }
                    }
                    $this->acervo->gravarEvento([
                        'codigo' => $codigo, 'id_evento' => $d['idEvento'] ?? null, 'nome' => $d['eventoNomeCompleto'] ?? null,
                        'nome_abreviado' => $d['eventoNomeAbreviado'] ?? null, 'ano' => $d['eventoAno'] ?? null, 'fase' => $fase,
                        'cargos' => $d['eventoCargos'] ?? null,
                    ], array_values($lista));
                    $eventos++;
                    $arquivos += count($lista);
                } catch (\Throwable $e) {
                    $falhas[] = "$codigo: " . $e->getMessage();
                    $log("falha em $codigo: " . $e->getMessage());
                }
            }
        }
        return ['eventos' => $eventos, 'arquivos' => $arquivos, 'falhas' => $falhas];
    }

    /** Catálogo da FGV: concursos do portal, PDFs de cada página do concurso e dos seus editais. */
    public function sincronizarFgv(callable $log, int $limiteSegundos = 3000, bool $retomar = true): array
    {
        if (!$this->fgv) return ['eventos' => 0, 'arquivos' => 0, 'falhas' => []];
        $inicio = time();
        $r = ['eventos' => 0, 'arquivos' => 0, 'falhas' => []];
        $recentes = $retomar ? $this->acervo->atualizadosDesde(20, 'fgv') : [];
        foreach ($this->fgv->listar() as $codigo) {
            if (time() - $inicio > $limiteSegundos) { $r['falhas'][] = 'tempo esgotado'; break; }
            if (isset($recentes[$codigo])) continue;
            try {
                $d = $this->fgv->detalhar($codigo);
                $lista = [];
                foreach ($d['arquivos'] as $a) {
                    $tipo = RegrasAcervo::tipoFgv($a['rotulo'], $a['contexto']);
                    $lista[] = ['nome_arquivo' => $a['nome_arquivo'], 'descricao' => $a['descricao'], 'tipo' => $tipo, 'data_arquivo' => null,
                        'url' => $a['url']] + RegrasAcervo::statusInicial($tipo, $a['nome_arquivo']);
                }
                $this->acervo->gravarEvento(['codigo' => $codigo, 'id_evento' => null, 'nome' => $d['nome'], 'nome_abreviado' => null,
                    'ano' => RegrasAcervo::anoFgv($codigo), 'fase' => $d['situacao'], 'cargos' => null], $lista, 'fgv');
                $r['eventos']++;
                $r['arquivos'] += count($lista);
            } catch (\Throwable $e) {
                $r['falhas'][] = "$codigo: " . $e->getMessage();
                $log("falha em fgv/$codigo: " . $e->getMessage());
            }
        }
        return $r;
    }

    /**
     * Catálogo de uma banca pelo agregador Estude Grátis (para bancas que não publicam as provas, como a FCC).
     * Cada prova do agregador vira um "evento" (código = endereço da prova no agregador).
     */
    public function sincronizarAgregador(string $banca, callable $log, int $limiteSegundos = 3000, bool $retomar = true): array
    {
        if (!$this->agregador) return ['eventos' => 0, 'arquivos' => 0, 'falhas' => []];
        $inicio = time();
        $r = ['eventos' => 0, 'arquivos' => 0, 'falhas' => []];
        $recentes = $retomar ? $this->acervo->atualizadosDesde(20 * 24, $banca) : [];   // a lista do agregador muda pouco
        foreach ($this->agregador->listar($banca) as $p) {
            if (time() - $inicio > $limiteSegundos) { $r['falhas'][] = 'tempo esgotado'; break; }
            if (isset($recentes[$p['slug']])) continue;
            try {
                $lista = [];
                foreach ($this->agregador->arquivos($p['slug']) as $a) {
                    $lista[] = ['nome_arquivo' => $a['nome_arquivo'], 'descricao' => $p['titulo'] . ' – ' . $a['rotulo'] . ' (via Estude Grátis)',
                        'tipo' => $a['tipo'], 'data_arquivo' => null, 'url' => $a['url']] + RegrasAcervo::statusInicial($a['tipo'], $a['nome_arquivo']);
                }
                $this->acervo->gravarEvento(['codigo' => $p['slug'], 'id_evento' => null, 'nome' => $p['titulo'], 'nome_abreviado' => null,
                    'ano' => $p['ano'], 'fase' => 'encerrado', 'cargos' => null], $lista, $banca);
                $r['eventos']++;
                $r['arquivos'] += count($lista);
            } catch (\Throwable $e) {
                $r['falhas'][] = "{$p['slug']}: " . $e->getMessage();
                $log("falha em $banca/{$p['slug']}: " . $e->getMessage());
            }
        }
        return $r;
    }

    /**
     * Processa até $n arquivos da fila: guarda o PDF no armazenamento (todos os tipos) e extrai o texto
     * (provas objetivas e gabaritos). Baixa cada arquivo uma vez. @return array{pdfs:int, textos:int, falhas:int}
     */
    public function processar(int $n, callable $log, int $limiteSegundos = 240, ?string $soBanca = null): array
    {
        $inicio = time();
        $r = ['pdfs' => 0, 'textos' => 0, 'falhas' => 0];
        $usados = [];
        foreach (array_keys($this->armazenamentos) as $b) $usados[$b] = $this->acervo->bytesGuardados($b);
        foreach ($this->acervo->pendentes($n, array_keys($this->armazenamentos), $this->pdf->disponivel(), $soBanca) as $a) {
            if (time() - $inicio > $limiteSegundos) break;
            $id = (string)$a['id'];
            $banca = (string)$a['banca'];
            $s3 = $this->armazenamentos[$banca] ?? null;
            $querPdf = $s3 !== null && $a['pdf_status'] === 'pendente';
            $querTexto = $a['status'] === 'pendente' && $this->pdf->disponivel();
            if (!$querPdf && !$querTexto) continue;
            if ($querPdf && $this->acervo->reaproveitar($id, (string)$a['url'])) { $r['pdfs']++; continue; }
            try {
                $cliente = match (true) {
                    $banca === 'fgv' && $this->fgv !== null => $this->fgv,
                    str_starts_with((string)$a['url'], 'https://www.estudegratis.com.br/') && $this->agregador !== null => $this->agregador,
                    default => $this->banca,
                };
                $b = $cliente->baixar($a['url'])['bytes'];
                if (!str_starts_with($b, '%PDF')) throw new \RuntimeException('o arquivo não é um PDF');
            } catch (\Throwable $e) {
                if ($querTexto) $this->acervo->registrarFalha($id, $e->getMessage());
                if ($querPdf) $this->acervo->falhaPdf($id, $e->getMessage());
                $log("falha ao baixar {$a['evento']}/{$a['nome_arquivo']}: " . $e->getMessage());
                $r['falhas']++;
                continue;
            }
            $sha = hash('sha256', $b);
            if ($querPdf) {
                if ($usados[$banca] + strlen($b) > $this->limiteBytes) {
                    $this->acervo->falhaPdf($id, 'limite de armazenamento atingido', true);
                } else {
                    try {
                        $objeto = $banca . '/' . $a['evento'] . '/' . $a['nome_arquivo'];
                        $s3->guardar($objeto, $b);
                        $this->acervo->gravarPdf($id, $objeto, strlen($b), $sha);
                        $usados[$banca] += strlen($b);
                        $r['pdfs']++;
                    } catch (\Throwable $e) {
                        $this->acervo->falhaPdf($id, $e->getMessage());
                        $log("falha ao guardar {$a['evento']}/{$a['nome_arquivo']}: " . $e->getMessage());
                        $r['falhas']++;
                    }
                }
            }
            if ($querTexto) {
                try {
                    $t = $this->pdf->extrair($b);
                    if (mb_strlen($t['texto']) < 50) throw new \RuntimeException('PDF sem texto (provavelmente digitalizado)');
                    $this->acervo->gravarTexto($id, $t['texto'], $t['paginas'], strlen($b), $sha);
                    $r['textos']++;
                } catch (\Throwable $e) {
                    $this->acervo->registrarFalha($id, $e->getMessage());
                    $log("falha ao extrair {$a['evento']}/{$a['nome_arquivo']}: " . $e->getMessage());
                    $r['falhas']++;
                }
            }
        }
        return $r;
    }
}
