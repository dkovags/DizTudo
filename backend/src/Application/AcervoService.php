<?php
declare(strict_types=1);

namespace DizTudo\Application;

use DizTudo\Domain\RegrasAcervo;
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
    ) {
    }

    /** @return array{eventos:int, arquivos:int, falhas:list<string>} */
    public function sincronizarCatalogo(callable $log, int $limiteSegundos = 3000): array
    {
        $inicio = time();
        $eventos = 0;
        $arquivos = 0;
        $falhas = [];
        $recentes = $this->acervo->atualizadosDesde(20);
        foreach (self::FASES as $fase) {
            foreach ($this->banca->listar($fase) as $resumo) {
                if (time() - $inicio > $limiteSegundos) { $falhas[] = 'tempo esgotado'; break 2; }
                $codigo = (string)($resumo['eventoURL'] ?? '');
                if ($codigo === '' || isset($recentes[$codigo])) continue;
                try {
                    $d = $this->banca->detalhar($codigo) ?? $resumo;
                    $lista = [];
                    foreach ($d['arquivosGabarito'] ?? [] as $a) {
                        $nome = (string)($a['nomeArquivo'] ?? '');
                        if ($nome === '') continue;
                        $tipo = RegrasAcervo::tipo((string)($a['descricaoArquivo'] ?? ''));
                        $lista[$nome] = ['nome_arquivo' => $nome, 'descricao' => $a['descricaoArquivo'] ?? null, 'tipo' => $tipo,
                            'data_arquivo' => RegrasAcervo::data($a['dataArquivo'] ?? null), 'url' => RegrasAcervo::url($codigo, $nome),
                            'status' => in_array($tipo, RegrasAcervo::TIPOS_EXTRAIR, true) ? 'pendente' : 'ignorado'];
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

    /** Extrai o texto de até $n arquivos pendentes, dentro do tempo. @return array{extraidos:int, falhas:int} */
    public function extrair(int $n, callable $log, int $limiteSegundos = 240): array
    {
        if (!$this->pdf->disponivel()) { $log('pdftotext indisponível no servidor'); return ['extraidos' => 0, 'falhas' => 0]; }
        $inicio = time();
        $ok = 0;
        $falhas = 0;
        foreach ($this->acervo->pendentes($n) as $a) {
            if (time() - $inicio > $limiteSegundos) break;
            try {
                $b = $this->banca->baixar($a['url']);
                if (!str_starts_with($b['bytes'], '%PDF')) throw new \RuntimeException('o arquivo não é um PDF');
                $t = $this->pdf->extrair($b['bytes']);
                if (mb_strlen($t['texto']) < 50) throw new \RuntimeException('PDF sem texto (provavelmente digitalizado)');
                $this->acervo->gravarTexto((string)$a['id'], $t['texto'], $t['paginas'], strlen($b['bytes']), hash('sha256', $b['bytes']));
                $ok++;
            } catch (\Throwable $e) {
                $this->acervo->registrarFalha((string)$a['id'], $e->getMessage());
                $log("falha em {$a['evento']}/{$a['nome_arquivo']}: " . $e->getMessage());
                $falhas++;
            }
        }
        return ['extraidos' => $ok, 'falhas' => $falhas];
    }
}
