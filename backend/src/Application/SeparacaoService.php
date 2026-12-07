<?php
declare(strict_types=1);

namespace DizTudo\Application;

use DizTudo\Domain\RegrasOrgaos;
use DizTudo\Domain\RegrasQuestoes;
use DizTudo\Domain\RegrasPacotes;
use DizTudo\Repository\AcervoRepository;
use DizTudo\Repository\ItensRepository;
use DizTudo\Repository\SeparacaoRepository;

/**
 * Primeira etapa da carga das questões (SG0036), sem IA: separa cada caderno em questões, detecta o formato da prova e o
 * nível do cargo, confere a separação (numeração, alternativas, gabarito) e marca o caderno como separado (vai para a
 * classificação), revisar (problema na separação) ou sem_questoes. Nada é gravado nas bases de questões aqui.
 */
final class SeparacaoService
{
    public function __construct(
        private readonly SeparacaoRepository $fila,
        private readonly AcervoRepository $acervo,
        private readonly ?ItensRepository $itens = null,
    ) {
    }

    /** @return array{cadernos:int, separados:int, revisar:int, sem_questoes:int, falhas:int, motivo:string} */
    public function processar(callable $log, int $segundos = 180, int $max = 400, ?array $bancas = null): array
    {
        $r = ['cadernos' => 0, 'separados' => 0, 'revisar' => 0, 'sem_questoes' => 0, 'falhas' => 0, 'motivo' => 'fila vazia'];
        $fim = time() + $segundos;
        $gabaritos = [];   // por evento, nesta rodada: os mesmos arquivos servem a todos os cadernos do concurso
        foreach ($this->fila->pendentes($max, $bancas) as $c) {
            if (time() >= $fim) { $r['motivo'] = 'tempo'; break; }
            $id = (string)$c['id'];
            try {
                $texto = $this->acervo->texto($id);
                if (RegrasPacotes::ehPacote((string)$c['nome_arquivo'], $texto)) {
                    $problemas = ['pacote_zip_pendente'];
                    if ($texto !== null) {
                        try {
                            $partes = RegrasPacotes::desmembrar($texto);
                            $problemas[] = 'pdfs_no_pacote:' . count($partes);
                        } catch (\InvalidArgumentException) {
                            $problemas[] = 'pacote_sem_marcadores_validos';
                        }
                    }
                    $this->fila->registrar($id, 'revisar', null, null, 0, $problemas, null);
                    $r['cadernos']++;
                    $r['revisar']++;
                    continue;
                }
                $formato = null;
                $lista = $texto === null ? [] : RegrasQuestoes::separar((string)$c['banca'], $texto, $formato);
                $r['cadernos']++;
                if (count($lista) < RegrasQuestoes::MIN_QUESTOES) {
                    $this->fila->registrar($id, 'sem_questoes', $formato, null, count($lista), ['poucas_questoes:' . count($lista)], null);
                    $r['sem_questoes']++;
                    continue;
                }
                $nivel = $this->nivel($c, (string)$texto);
                $comGabarito = $this->comGabarito($c, $lista, (string)$formato, $gabaritos);
                $conf = RegrasQuestoes::conferir($lista, (string)$formato, $comGabarito);
                $situacao = $conf['bloqueia'] ? 'revisar' : 'separado';
                $this->fila->registrar($id, $situacao, $formato, $nivel, count($lista), $conf['problemas'], $comGabarito);
                $r[$situacao === 'separado' ? 'separados' : 'revisar']++;
            } catch (\Throwable $e) {
                $r['falhas']++;
                $log("separação: caderno $id: " . $e->getMessage());
            }
        }
        return $r;
    }

    /** Nível do cargo: pela descrição, pelo arquivo e pela capa; senão, pelo cargo do catálogo; senão, se todos os cargos do evento têm o mesmo nível. */
    private function nivel(array $c, string $texto): ?string
    {
        $n = RegrasQuestoes::nivel((string)($c['descricao'] ?? ''), (string)$c['nome_arquivo'], $texto);
        if ($n !== null) return $n;
        $cargos = $this->fila->cargos((string)$c['evento_id']);
        if (!$cargos) return null;
        $id = RegrasOrgaos::cargoDoCaderno($cargos, (string)($c['descricao'] ?? ''), (string)$c['nome_arquivo']);
        if ($id !== null) return RegrasQuestoes::nivel($cargos[(string)$id] ?? '');
        $niveis = array_unique(array_map(fn($nome) => RegrasQuestoes::nivel($nome), $cargos));
        return count($niveis) === 1 ? reset($niveis) : null;
    }

    /**
     * Quantas questões do caderno o gabarito do concurso responde (null = sem como saber: sem repositório de itens).
     * @param array<string, list<array<string,mixed>>> $cache seções de gabarito por evento
     */
    private function comGabarito(array $c, array $lista, string $formato, array &$cache): ?int
    {
        if (!$this->itens) return null;
        $chave = $c['banca'] . ':' . $c['evento'];
        if (!isset($cache[$chave])) {
            $cache[$chave] = [];
            foreach ($this->itens->gabaritos((string)$c['banca'], (string)$c['evento']) as $g) {
                $t = $this->acervo->texto((string)$g['id']);
                if ($t === null) continue;
                foreach (RegrasQuestoes::lerGabarito($t) as $s) $cache[$chave][] = $s + ['rotulo' => (string)$g['descricao']];
            }
            if (count($cache) > 50) array_shift($cache);
        }
        if (!$cache[$chave]) return 0;
        $numeros = array_column($lista, 'n');
        $par = RegrasQuestoes::parearGabarito((string)($c['descricao'] ?? ''), $numeros, $formato === 'certo_errado', $cache[$chave]);
        return $par === null ? 0 : count(array_intersect_key($par, array_flip($numeros)));
    }
}
