<?php
declare(strict_types=1);

namespace DizTudo\Application;

use DizTudo\Domain\RegrasIntegridade;
use DizTudo\Domain\RegrasQuestoes;
use DizTudo\Infra\Db\BasesQuestoes;
use DizTudo\Infra\Db\Database;
use DizTudo\Infra\Db\Json;
use DizTudo\Repository\AcervoRepository;
use DizTudo\Repository\ExpurgoQuestoesRepository;

/**
 * Recarga dos cadernos de uma banca nas bases depois de uma correção do separador (migração 045, recarga_questoes).
 * Trabalha um concurso por vez, porque o texto de uma questão repetida entre cargos fica gravado uma vez só por
 * concurso: separa de novo todos os cadernos do concurso, guarda a classificação atual de cada questão como pronta
 * com o hash novo (casando por caderno e número), registra no expurgo o que mudou ou sumiu, apaga os cadernos do
 * concurso na base e os devolve à fila como 'separado'. A carga grava de novo, com o texto, o gabarito e a
 * classificação (pela pronta). Se algum caderno do concurso não puder ser lido, ou a nova separação perder questões
 * demais, o concurso fica como está (recarga 'falhou') e o caso vai para o expurgo.
 */
final class RecargaService
{
    /** Fração mínima de questões da carga antiga que a nova separação precisa manter, caderno a caderno. */
    private const MANTER = 0.9;

    public function __construct(
        private readonly Database $db,
        private readonly AcervoRepository $acervo,
        private readonly BasesQuestoes $bases,
        private readonly ExpurgoQuestoesRepository $expurgo,
    ) {
    }

    /** @return array{concursos:int, cadernos:int, prontas:int, ausentes:int, falhas:int, motivo:string} */
    public function processar(callable $log, int $segundos = 120, ?array $bancas = null): array
    {
        $r = ['concursos' => 0, 'cadernos' => 0, 'prontas' => 0, 'ausentes' => 0, 'falhas' => 0, 'motivo' => 'fila vazia'];
        if (!$this->db->one("select to_regclass('diztudo.recarga_questoes')::text as t")['t']) return $r;
        $inicio = time();
        $vistos = [];
        while (true) {
            if (time() - $inicio > $segundos) { $r['motivo'] = 'tempo'; break; }
            $g = $this->db->one("select r.base, r.concurso_id from diztudo.recarga_questoes r join diztudo.acervo_arquivos a on a.id = r.arquivo_id
                 where r.situacao = 'pendente' and (?::text[] is null or a.banca = any(?::text[]))
                   and not (r.base || ':' || r.concurso_id = any(?::text[]))
                 group by r.base, r.concurso_id order by min(r.arquivo_id) limit 1",
                [$bancas ? '{' . implode(',', $bancas) . '}' : null, $bancas ? '{' . implode(',', $bancas) . '}' : null, '{' . implode(',', $vistos) . '}']);
            if (!$g) break;
            $vistos[] = $g['base'] . ':' . $g['concurso_id'];
            try {
                $c = $this->concurso((string)$g['base'], (int)$g['concurso_id'], $log);
            } catch (\Throwable $e) {
                $log("recarga: concurso {$g['concurso_id']} ({$g['base']}): " . $e->getMessage());
                $r['falhas']++;
                continue;
            }
            $r['concursos']++;
            if ($c['ok']) {
                $r['cadernos'] += $c['cadernos'];
                $r['prontas'] += $c['prontas'];
                $r['ausentes'] += $c['ausentes'];
            } else {
                $r['falhas']++;
            }
        }
        return $r;
    }

    /** @return array{ok:bool, cadernos:int, prontas:int, ausentes:int} */
    private function concurso(string $baseId, int $concursoId, callable $log): array
    {
        $base = $this->bases->db($baseId);
        if ($base === null) throw new \RuntimeException('base não configurada');
        $pendentes = array_map(fn($l) => (string)$l['arquivo_id'], $this->db->query(
            "select arquivo_id from diztudo.recarga_questoes where base = ? and concurso_id = ? and situacao = 'pendente'", [$baseId, $concursoId]));
        $naBase = array_map(fn($l) => (string)$l['arquivo_id'], $base->query('select arquivo_id from diztudo.cadernos where concurso_id = ?', [$concursoId]));
        $ids = array_values(array_unique(array_merge($pendentes, $naBase)));
        $lista = '{' . implode(',', $ids) . '}';
        $arquivos = [];
        foreach ($this->db->query('select a.id, a.banca, a.evento from diztudo.acervo_arquivos a where a.id = any(?::bigint[])', [$lista]) as $a) $arquivos[(string)$a['id']] = $a;

        // carga antiga: classificação, gabarito e fim do enunciado (onde o comando colado aparecia)
        $antigas = [];
        foreach ($base->query("select q.arquivo_id, q.numero, q.hash, k.disciplina, k.assunto, k.fonte, g.resposta as gabarito, g.fonte as gabarito_fonte,
                right(t.enunciado, 240) as fim
              from diztudo.questoes q
              left join diztudo.classificacoes k on k.questao_id = q.id
              left join diztudo.gabarito_vigente g on g.questao_id = q.id
              left join diztudo.questoes_texto t on t.questao_id = q.id
             where q.arquivo_id = any(?::bigint[])", [$lista]) as $q) {
            $antigas[(string)$q['arquivo_id']][(int)$q['numero']] = $q;
        }
        $semClassificacao = [];
        foreach ($antigas as $qs) foreach ($qs as $q) if ($q['disciplina'] === null) $semClassificacao[] = (string)$q['hash'];
        $prontasAntigas = [];
        if ($semClassificacao) {
            foreach ($this->db->query('select hash, disciplina, assunto, fonte from diztudo.classificacoes_prontas where hash = any(?::text[])',
                ['{' . implode(',', array_unique($semClassificacao)) . '}']) as $p) $prontasAntigas[(string)$p['hash']] = $p;
        }

        // nova separação de cada caderno do concurso, com a mesma quarentena da carga
        $novas = [];
        $problemas = [];
        foreach ($ids as $id) {
            $a = $arquivos[$id] ?? null;
            $texto = $a ? $this->acervo->texto($id) : null;
            if ($texto === null) { $problemas[$id] = ['motivo' => 'texto_indisponivel']; continue; }
            $formato = null;
            $sep = RegrasQuestoes::separar((string)$a['banca'], $texto, $formato);
            $seguradas = RegrasIntegridade::motivosDefeito($sep);
            foreach ($sep as $q) {
                if (!isset($seguradas[(int)$q['n']])) $novas[$id][(int)$q['n']] = RegrasQuestoes::hash((string)$q['texto']);
            }
            $antes = count($antigas[$id] ?? []);
            $mantidas = count(array_intersect_key($antigas[$id] ?? [], $novas[$id] ?? []));
            if ($antes > 0 && $mantidas < $antes * self::MANTER) {
                $problemas[$id] = ['motivo' => 'nova_separacao_perde_questoes', 'antes' => $antes, 'depois' => count($novas[$id] ?? []), 'mantidas' => $mantidas];
            }
        }
        if ($problemas) {
            $linhas = [];
            foreach ($problemas as $id => $p) {
                $a = $arquivos[$id] ?? ['banca' => 'cebraspe', 'evento' => null];
                $linhas[] = ['etapa' => 'recarga', 'motivo' => $p['motivo'], 'banca' => (string)$a['banca'], 'evento' => $a['evento'], 'concurso_id' => $concursoId,
                    'arquivo_id' => $id, 'base' => $baseId, 'detalhe' => $p + ['concurso_mantido' => true]];
            }
            $this->expurgo->registrar($linhas);
            $this->db->execute("update diztudo.recarga_questoes set situacao = 'falhou', detalhe = ?::jsonb where base = ? and concurso_id = ? and situacao = 'pendente'",
                [Json::codificar(['problemas' => $problemas]), $baseId, $concursoId]);
            $log("recarga: concurso $concursoId ($baseId) mantido como estava: " . count($problemas) . ' caderno(s) com problema');
            return ['ok' => false, 'cadernos' => 0, 'prontas' => 0, 'ausentes' => 0];
        }

        // classificação atual vira pronta com o hash novo; o que mudou ou sumiu vai para o expurgo
        $prontas = [];
        $expurgo = [];
        $ausentes = 0;
        foreach ($antigas as $id => $qs) {
            $a = $arquivos[$id] ?? ['banca' => 'cebraspe', 'evento' => null];
            foreach ($qs as $n => $q) {
                $cls = $q['disciplina'] !== null ? $q : ($prontasAntigas[(string)$q['hash']] ?? null);
                $novo = $novas[$id][$n] ?? null;
                $comum = ['banca' => (string)$a['banca'], 'evento' => $a['evento'], 'concurso_id' => $concursoId, 'arquivo_id' => $id, 'numero' => $n, 'base' => $baseId];
                if ($novo === null) {
                    $ausentes++;
                    $expurgo[] = $comum + ['etapa' => 'recarga', 'motivo' => 'questao_ausente_na_nova_separacao', 'hash' => (string)$q['hash'],
                        'detalhe' => ['disciplina' => $cls['disciplina'] ?? null, 'assunto' => $cls['assunto'] ?? null, 'fonte' => $cls['fonte'] ?? null,
                            'gabarito' => $q['gabarito'], 'gabarito_fonte' => $q['gabarito_fonte'], 'fim_do_enunciado' => $q['fim']]];
                    continue;
                }
                if ($cls !== null && $cls['disciplina'] !== null) {
                    $prontas[] = ['hash' => $novo, 'disciplina' => $cls['disciplina'], 'assunto' => $cls['assunto'], 'fonte' => (string)($cls['fonte'] ?? 'recarga'),
                        'arquivo_id' => (int)$id, 'n' => $n];
                }
                if ($novo !== (string)$q['hash']) {
                    $expurgo[] = $comum + ['etapa' => 'recarga', 'motivo' => 'texto_corrigido', 'hash' => $novo, 'situacao' => 'tratado',
                        'detalhe' => ['hash_antigo' => (string)$q['hash'], 'fim_do_enunciado_antigo' => $q['fim'], 'gabarito' => $q['gabarito']]];
                }
            }
        }
        foreach (array_chunk($prontas, 500) as $parte) {
            $this->db->execute("insert into diztudo.classificacoes_prontas (hash, disciplina, assunto, fonte, arquivo_id, n)
                select x.hash, x.disciplina, x.assunto, x.fonte, x.arquivo_id, x.n
                  from jsonb_to_recordset(?::jsonb) as x(hash text, disciplina text, assunto text, fonte text, arquivo_id bigint, n smallint)
                on conflict (hash) do nothing", [Json::codificar($parte)]);
        }
        $this->expurgo->registrar($expurgo);

        // apaga na base (questões, textos, gabaritos e classificações vão junto) e devolve à fila para a carga
        $base->execute('delete from diztudo.cadernos where arquivo_id = any(?::bigint[])', [$lista]);
        $this->db->execute("update diztudo.fila_questoes set situacao = 'separado', tentativas = 0, atualizado_em = now()
             where arquivo_id = any(?::bigint[]) and situacao in ('carregado', 'classificado')", [$lista]);
        $this->db->execute("update diztudo.recarga_questoes set situacao = 'feito', feito_em = now(), detalhe = ?::jsonb
             where arquivo_id = any(?::bigint[]) and situacao = 'pendente'",
            [Json::codificar(['cadernos' => count($ids), 'prontas' => count($prontas), 'ausentes' => $ausentes]), $lista]);
        $log("recarga: concurso $concursoId ($baseId): " . count($ids) . ' caderno(s), ' . count($prontas) . " classificações guardadas, $ausentes ausente(s)");
        return ['ok' => true, 'cadernos' => count($ids), 'prontas' => count($prontas), 'ausentes' => $ausentes];
    }
}
