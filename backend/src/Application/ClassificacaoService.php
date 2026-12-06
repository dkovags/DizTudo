<?php
declare(strict_types=1);

namespace DizTudo\Application;

use DizTudo\Domain\RegrasQuestoes;
use DizTudo\Infra\Ia\ErroIa;
use DizTudo\Infra\Ia\Modelo;
use DizTudo\Repository\AcervoRepository;
use DizTudo\Repository\QuestoesRepository;

/**
 * Separa os cadernos de prova em questões e classifica cada questão por disciplina e assunto com a IA, aos poucos
 * (roda nas tarefas agendadas do acervo, quando a fila de PDFs da banca já acabou). Respeita um limite diário de
 * pedidos, porque a cota gratuita da IA é dividida com os usuários.
 */
final class ClassificacaoService
{
    public function __construct(
        private readonly QuestoesRepository $questoes,
        private readonly AcervoRepository $acervo,
        private readonly ?Modelo $ia,
        private readonly int $limiteDiario = 400,
    ) {
    }

    /** @return array{cadernos:int, questoes:int, pedidos:int, motivo:string} */
    public function processar(callable $log, int $limiteSegundos = 400, int $maxCadernos = 8): array
    {
        $r = ['cadernos' => 0, 'questoes' => 0, 'pedidos' => 0, 'motivo' => 'fila vazia'];
        if (!$this->ia) { $r['motivo'] = 'IA desligada'; return $r; }
        $inicio = time();
        foreach ($this->questoes->cadernos($maxCadernos) as $c) {
            if (time() - $inicio > $limiteSegundos) { $r['motivo'] = 'tempo'; break; }
            $id = (string)$c['id'];
            $texto = $this->acervo->texto($id);
            $lista = $texto === null ? [] : RegrasQuestoes::separar((string)$c['banca'], $texto);
            if (count($lista) < RegrasQuestoes::MIN_QUESTOES) {
                $this->questoes->marcar($id, 'sem_questoes');
                $log("questões: caderno $id sem questões reconhecíveis (" . count($lista) . ')');
                continue;
            }
            $conhecidas = $this->questoes->conhecidas((string)$c['banca'], (string)$c['evento']);
            $faltam = [];
            foreach ($lista as $k => $q) {
                $lista[$k]['hash'] = RegrasQuestoes::hash($q['texto']);
                $lista[$k] += $conhecidas[$lista[$k]['hash']] ?? ['disciplina' => null, 'assunto' => null];
                if ($lista[$k]['disciplina'] === null) $faltam[] = $k;
            }
            try {
                foreach (array_chunk($faltam, RegrasQuestoes::POR_PEDIDO) as $grupo) {
                    if ($this->questoes->pedidosHoje() >= $this->limiteDiario) { $r['motivo'] = 'limite diário'; return $r; }
                    $qs = array_map(fn($k) => $lista[$k], $grupo);
                    $this->questoes->contarPedido();
                    $r['pedidos']++;
                    $resp = $this->ia->enviar(RegrasQuestoes::prompt((string)$c['banca'], $qs));
                    $cls = RegrasQuestoes::lerClassificacao(RegrasQuestoes::json($resp['texto']), array_column($qs, 'n'));
                    if (count($cls) < count($qs) * 0.6) throw new \RuntimeException('a IA classificou só ' . count($cls) . ' de ' . count($qs));
                    foreach ($grupo as $k) if (isset($cls[$lista[$k]['n']])) $lista[$k] = $cls[$lista[$k]['n']] + $lista[$k];
                }
            } catch (ErroIa $e) {
                if ($e->sobrecarga) { $r['motivo'] = 'cota da IA no momento'; $log('questões: ' . $e->getMessage()); return $r; }
                $this->questoes->falhou($id);
                $log("questões: caderno $id: " . $e->getMessage());
                continue;
            } catch (\Throwable $e) {
                $this->questoes->falhou($id);
                $log("questões: caderno $id: " . $e->getMessage());
                continue;
            }
            $this->questoes->gravar($c, array_map(fn($q) => ['n' => $q['n'], 'hash' => $q['hash'], 'disciplina' => $q['disciplina'], 'assunto' => $q['assunto']], $lista));
            $r['cadernos']++;
            $r['questoes'] += count($lista);
        }
        return $r;
    }
}
