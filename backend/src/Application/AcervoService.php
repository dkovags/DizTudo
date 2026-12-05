<?php
declare(strict_types=1);

namespace DizTudo\Application;

use DizTudo\Domain\RegrasAcervo;
use DizTudo\Infra\Armazenamento\ClienteS3;
use DizTudo\Infra\Cebraspe\ClienteCebraspe;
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
        private readonly ?ClienteS3 $armazenamento = null,
        private readonly int $limiteBytes = 4_700_000_000,   // o plano gratuito do Neon guarda até 5 GB de objetos
    ) {
    }

    /** @return array{eventos:int, arquivos:int, falhas:list<string>} */
    public function sincronizarCatalogo(callable $log, int $limiteSegundos = 3000, bool $retomar = true): array
    {
        $inicio = time();
        $eventos = 0;
        $arquivos = 0;
        $falhas = [];
        $recentes = $retomar ? $this->acervo->atualizadosDesde(20) : [];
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
                                + RegrasAcervo::statusInicial($tipo);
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

    /**
     * Processa até $n arquivos da fila: guarda o PDF no armazenamento (todos os tipos) e extrai o texto
     * (provas objetivas e gabaritos). Baixa cada arquivo uma vez. @return array{pdfs:int, textos:int, falhas:int}
     */
    public function processar(int $n, callable $log, int $limiteSegundos = 240): array
    {
        $inicio = time();
        $r = ['pdfs' => 0, 'textos' => 0, 'falhas' => 0];
        $comPdf = $this->armazenamento !== null;
        $usados = $comPdf ? $this->acervo->bytesGuardados() : 0;
        foreach ($this->acervo->pendentes($n, $comPdf, $this->pdf->disponivel()) as $a) {
            if (time() - $inicio > $limiteSegundos) break;
            $id = (string)$a['id'];
            $querPdf = $comPdf && $a['pdf_status'] === 'pendente';
            $querTexto = $a['status'] === 'pendente' && $this->pdf->disponivel();
            if (!$querPdf && !$querTexto) continue;
            try {
                $b = $this->banca->baixar($a['url'])['bytes'];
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
                if ($usados + strlen($b) > $this->limiteBytes) {
                    $this->acervo->falhaPdf($id, 'limite de armazenamento atingido', true);
                } else {
                    try {
                        $objeto = 'cebraspe/' . $a['evento'] . '/' . $a['nome_arquivo'];
                        $this->armazenamento->guardar($objeto, $b);
                        $this->acervo->gravarPdf($id, $objeto, strlen($b), $sha);
                        $usados += strlen($b);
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
