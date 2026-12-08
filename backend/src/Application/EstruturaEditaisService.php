<?php
declare(strict_types=1);

namespace DizTudo\Application;

use DizTudo\Domain\RegrasEdital;
use DizTudo\Domain\RegrasQuestoes;
use DizTudo\Infra\Db\ErroBanco;
use DizTudo\Infra\Ia\ErroIa;
use DizTudo\Infra\Ia\Modelo;
use DizTudo\Repository\AcervoRepository;
use DizTudo\Repository\EditaisRepository;

/**
 * Extração em massa da estrutura dos editais de abertura no servidor (autorizada pelo Diego em 06/12/2026): um pedido à
 * IA por edital, com todos os cargos (disciplinas comuns uma vez só), gravado em edital_cargos → edital_blocos →
 * edital_conteudos → edital_topicos. Concursos mais recentes primeiro. Limite diário próprio (ia.editais_diaria) e
 * tempo por rodada; a interface passa a usar a estrutura gravada sem gastar IA no navegador.
 */
final class EstruturaEditaisService
{
    private const MIN_TEXTO = 3000;

    /** @param array<string, array{nome:string, apelidos:list<string>}> $disciplinas taxonomia para reconhecer os nomes (TaxonomiaRepository::paraReconhecer) */
    public function __construct(
        private readonly EditaisRepository $editais,
        private readonly AcervoRepository $acervo,
        private readonly ?Modelo $ia,
        private readonly array $disciplinas,
        private readonly int $limiteDiario = 60,
        private readonly ?\Closure $contarPedido = null,
        private readonly ?\Closure $lerObjeto = null,   // fn(string $banca, int $deposito, string $objeto): string (lotes da migração 050)
    ) {
    }

    /** @return array{editais:int, cargos:int, sem_estrutura:int, falhas:int, motivo:string} */
    public function processar(callable $log, int $limiteSegundos = 240, int $max = 10): array
    {
        $r = ['editais' => 0, 'cargos' => 0, 'sem_estrutura' => 0, 'falhas' => 0, 'motivo' => 'fila vazia', 'prontas' => 0];
        $inicio = time();
        // lotes no armazenamento (migração 050): cada estrutura do arquivo vira uma pronta, depois de conferido o SHA-256
        if ($this->lerObjeto !== null) {
            foreach ($this->editais->lotesPendentes(20) as $l) {
                try {
                    $corpo = ($this->lerObjeto)($l['banca'], $l['deposito'], $l['objeto']);
                    if (!hash_equals($l['sha256'], hash('sha256', $corpo))) throw new \RuntimeException('SHA-256 diferente do registrado');
                    $json = str_ends_with($l['objeto'], '.gz') ? @gzdecode($corpo) : $corpo;
                    $dados = is_string($json) ? json_decode($json, true) : null;
                    if (!is_array($dados)) throw new \RuntimeException('conteúdo não é JSON');
                    $n = 0;
                    foreach ($dados as $id => $estrutura) {
                        if (!ctype_digit((string)$id) || !is_array($estrutura)) continue;
                        if ($this->editais->gravarPronta((string)$id, json_encode($estrutura, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $l['fonte'])) $n++;
                    }
                    $this->editais->marcarLote($l['objeto'], null, $n);
                    $log("editais: lote {$l['objeto']}: $n estrutura(s) recebida(s)");
                } catch (ErroBanco $e) {
                    $r['motivo'] = 'banco indisponível';
                    $log("editais: lote {$l['objeto']}: " . $e->getMessage());
                    return $r;
                } catch (\Throwable $e) {
                    try { $this->editais->marcarLote($l['objeto'], $e->getMessage()); } catch (\Throwable) {}
                    $log("editais: lote {$l['objeto']}: " . $e->getMessage());
                }
            }
        }
        // estruturas prontas (migração 048, feitas por subagentes do Claude): aplicadas sem IA, antes de tudo
        foreach ($this->editais->prontas(200) as $p) {
            if (time() - $inicio > $limiteSegundos) { $r['motivo'] = 'tempo'; return $r; }
            try {
                $lido = RegrasEdital::lerTodos(json_decode($p['estrutura'], true), $this->disciplinas);
                if (!$lido['cargos']) { $this->editais->marcarPronta($p['id'], 'sem cargos válidos'); continue; }
                foreach ($lido['cargos'] as $c) $this->editais->gravar($p['id'], $c);
                $this->editais->registrar($p['id'], 'ok', count($lido['cargos']), $lido['data_prova'], null);
                $this->editais->marcarPronta($p['id'], null);
                $r['prontas']++;
                $r['cargos'] += count($lido['cargos']);
            } catch (ErroBanco $e) {
                $log("editais: pronta {$p['id']}: " . $e->getMessage());
                if ($e->violouRestricao()) {   // dado recusado pelo banco não é banco fora do ar: registra o erro e segue para a próxima
                    try { $this->editais->marcarPronta($p['id'], $e->getMessage()); } catch (\Throwable) {}
                    continue;
                }
                $r['motivo'] = 'banco indisponível';
                return $r;
            } catch (\Throwable $e) {
                try { $this->editais->marcarPronta($p['id'], $e->getMessage()); } catch (\Throwable) {}
                $log("editais: pronta {$p['id']}: " . $e->getMessage());
            }
        }
        if (!$this->ia) { $r['motivo'] = 'IA desligada'; return $r; }
        foreach ($this->editais->pendentes($max) as $ed) {
            if (time() - $inicio > $limiteSegundos) { $r['motivo'] = 'tempo'; break; }
            if ($this->editais->tentadosHoje() >= $this->limiteDiario) { $r['motivo'] = 'limite diário'; break; }
            $id = $ed['id'];
            try {
                $texto = (string)$this->acervo->texto($id);
                if (mb_strlen(trim($texto)) < self::MIN_TEXTO) {
                    $this->editais->registrar($id, 'sem_estrutura', 0, null, 'texto curto');
                    $r['sem_estrutura']++;
                    continue;
                }
                if ($this->contarPedido) ($this->contarPedido)();
                $resp = $this->ia->enviar(RegrasEdital::promptTodos(RegrasEdital::trecho($texto)));
                $lido = RegrasEdital::lerTodos(RegrasQuestoes::json($resp['texto']), $this->disciplinas);
                if (!$lido['cargos']) {
                    $this->editais->registrar($id, 'sem_estrutura', 0, $lido['data_prova'], null);
                    $r['sem_estrutura']++;
                    continue;
                }
                foreach ($lido['cargos'] as $c) $this->editais->gravar($id, $c);
                $this->editais->registrar($id, 'ok', count($lido['cargos']), $lido['data_prova'], null);
                $r['editais']++;
                $r['cargos'] += count($lido['cargos']);
            } catch (ErroIa $e) {
                if ($e->sobrecarga) { $r['motivo'] = 'cota da IA no momento'; $log('editais: ' . $e->getMessage()); break; }
                $this->falhou($id, $e, $r, $log);
            } catch (ErroBanco $e) {
                $r['motivo'] = 'banco indisponível';
                $log("editais: edital $id: " . $e->getMessage());
                break;
            } catch (\Throwable $e) {
                $this->falhou($id, $e, $r, $log);
            }
        }
        return $r;
    }

    private function falhou(string $id, \Throwable $e, array &$r, callable $log): void
    {
        $r['falhas']++;
        $log("editais: edital $id: " . $e->getMessage());
        try { $this->editais->registrar($id, 'falhou', null, null, $e->getMessage()); } catch (\Throwable) {}
    }
}
