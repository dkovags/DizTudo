<?php
declare(strict_types=1);

namespace DizTudo\Repository;

use DizTudo\Domain\RegrasQuestoes;
use DizTudo\Infra\Db\BasesQuestoes;
use DizTudo\Infra\Db\Database;

/**
 * Resumo das famílias de questões parecidas no banco central (familias e familia_concursos): quantos concursos
 * cobraram cada família, em que anos, e a questão representante (a mais recente com gabarito válido). É refeito, para
 * as famílias afetadas, sempre que questões são gravadas, ganham gabarito ou mudam de base (rotação). Com ele, o
 * caderno escolhe as questões consultando só o central e acorda apenas a base de cada questão escolhida.
 */
final class FamiliasRepository
{
    public function __construct(private readonly Database $central, private readonly BasesQuestoes $bases)
    {
    }

    /** Refaz o resumo das famílias, lendo todas as bases da banca. @param list<string|int> $familias */
    public function atualizar(string $banca, array $familias): void
    {
        $familias = array_values(array_unique(array_map('strval', $familias)));
        if (!$familias) return;
        foreach (array_chunk($familias, 500) as $parte) $this->atualizarParte($banca, $parte);
    }

    private function atualizarParte(string $banca, array $familias): void
    {
        $lista = '{' . implode(',', $familias) . '}';
        $concursos = [];   // família => [evento_id => [ano, concurso_id]]
        $disciplina = [];
        $rep = [];         // família => [base, id, ano, assunto]
        foreach ($this->bases->daBanca($banca) as $baseId => $b) {
            foreach ($b->query('select t.familia, c.evento_id, max(c.concurso_id) as concurso_id, max(c.ano) as ano, max(k.disciplina) as disciplina
                  from diztudo.questoes_texto t join diztudo.questoes q on q.id = t.questao_id join diztudo.cadernos c on c.arquivo_id = q.arquivo_id
                  left join diztudo.classificacoes k on k.questao_id = q.id
                 where t.familia = any(?::bigint[]) group by t.familia, c.evento_id', [$lista]) as $l) {
                $concursos[(string)$l['familia']][(string)$l['evento_id']] = [$l['ano'], (string)$l['concurso_id']];
                $disciplina[(string)$l['familia']] ??= (string)$l['disciplina'];
            }
            foreach ($b->query("select distinct on (t.familia) t.familia, q.id, c.ano, k.assunto
                  from diztudo.questoes_texto t join diztudo.questoes q on q.id = t.questao_id join diztudo.cadernos c on c.arquivo_id = q.arquivo_id
                  left join diztudo.classificacoes k on k.questao_id = q.id
                  join diztudo.gabarito_vigente g on g.questao_id = q.id
                 where t.familia = any(?::bigint[]) and g.resposta in ('A','B','C','D','E')
                 order by t.familia, c.ano desc nulls last, q.id desc", [$lista]) as $l) {
                $f = (string)$l['familia'];
                $novo = [$baseId, (string)$l['id'], $l['ano'] !== null ? (int)$l['ano'] : null, $l['assunto']];
                if (!isset($rep[$f]) || [$novo[2] ?? -1, (int)$novo[1]] > [$rep[$f][2] ?? -1, (int)$rep[$f][1]]) $rep[$f] = $novo;
            }
        }
        $db = $this->central;
        // o concurso vem gravado em cada caderno (bancas/005): cargos do mesmo concurso contam uma vez
        $db->transaction(function () use ($db, $banca, $familias, $lista, $concursos, $disciplina, $rep) {
            $db->execute('delete from diztudo.familia_concursos where familia = any(?::bigint[])', [$lista]);
            $sem = array_values(array_diff($familias, array_map('strval', array_keys($concursos))));
            if ($sem) $db->execute('delete from diztudo.familias where id = any(?::bigint[])', ['{' . implode(',', $sem) . '}']);
            foreach ($concursos as $f => $evs) {
                $r = $rep[(string)$f] ?? [null, null, null, null];
                $db->execute('insert into diztudo.familias (id, banca, disciplina, assunto, concursos, rep_base, rep_id, rep_ano) values (?, ?, ?, ?, ?, ?, ?, ?)
                    on conflict (id) do update set disciplina = excluded.disciplina, assunto = excluded.assunto, concursos = excluded.concursos,
                      rep_base = excluded.rep_base, rep_id = excluded.rep_id, rep_ano = excluded.rep_ano, atualizado_em = now()',
                    [$f, $banca, $disciplina[(string)$f] ?? '', $r[3], count(array_unique(array_map(fn($x) => $x[1], $evs))), $r[0], $r[1], $r[2]]);
                $valores = [];
                $params = [];
                foreach ($evs as $ev => [$ano, $conc]) { $valores[] = '(?, ?, ?, ?::int)'; array_push($params, $f, $ev, $ano, $conc); }
                $db->execute('insert into diztudo.familia_concursos (familia, evento_id, ano, concurso_id) values ' . implode(', ', $valores), $params);
            }
        });
    }

    /**
     * Candidatas para um caderno, só pelo central: uma questão por família (a representante), com a frequência da
     * família no período, até $porAssunto por assunto.
     * @return list<array{id:string, familia:string, assunto:?string, ano:?int, freq:int, pos:int}>
     */
    public function candidatas(string $banca, string $disciplina, ?string $assunto, ?int $desde, int $porAssunto): array
    {
        $periodo = $desde !== null ? ' and fc.ano >= ?' : '';
        $filtro = ($desde !== null ? ' and f.rep_ano >= ?' : '') . ($assunto !== null ? ' and (f.assunto = ? or exists (select 1 from diztudo.assuntos filho where filho.disciplina=f.disciplina and filho.codigo=f.assunto and filho.pai=? and filho.ativo))' : '');
        $aliases = [];
        foreach (RegrasQuestoes::aliases($disciplina) as $codigo => [$d, $a]) {
            $pai = RegrasQuestoes::hierarquia()[$disciplina][$codigo]['pai'] ?? null;
            if ($assunto === null || $codigo === $assunto || $pai === $assunto) {
                $aliases[] = ['disciplina' => $d, 'assunto' => $a];
            }
        }
        $condicao = "(f.disciplina = ? $filtro)";
        $parametros = array_merge($desde !== null ? [$desde] : [], [$banca, $disciplina],
            $desde !== null ? [$desde] : [], $assunto !== null ? [$assunto,$assunto] : []);
        if ($aliases) {
            $condicao = "($condicao or ((f.disciplina,f.assunto) in
                (select x.disciplina,x.assunto from jsonb_to_recordset(?::jsonb) x(disciplina text,assunto text))"
                . ($desde !== null ? ' and f.rep_ano >= ?' : '') . '))';
            $parametros[] = json_encode($aliases, JSON_THROW_ON_ERROR);
            if ($desde !== null) $parametros[] = $desde;
        }
        $parametros[] = $porAssunto;
        return array_map(fn($l) => ['id' => $l['rep_base'] . ':' . $l['rep_id'], 'familia' => (string)$l['id'], 'assunto' => $l['assunto'],
            'ano' => $l['rep_ano'] !== null ? (int)$l['rep_ano'] : null, 'freq' => (int)$l['freq'], 'pos' => (int)$l['pos']], $this->central->query(
            "with f as (
               select f.id, f.assunto, f.rep_base, f.rep_id, f.rep_ano, count(distinct coalesce(fc.concurso_id, -fc.evento_id)) as freq
                 from diztudo.familias f join diztudo.familia_concursos fc on fc.familia = f.id $periodo
                where f.banca = ? and $condicao and f.rep_id is not null
                group by f.id),
             p as (select f.*, row_number() over (partition by assunto order by freq desc, rep_ano desc nulls last, id desc) as pos from f)
             select * from p where pos <= ? order by freq desc, rep_ano desc nulls last, id desc",
            $parametros));
    }

    /** Concursos de cada família (com o nome), para "onde mais caiu". @param list<string> $familias @return array<string, list<array{evento_id:string, nome:string, ano:?string}>> */
    public function concursos(array $familias): array
    {
        if (!$familias) return [];
        $r = [];
        // um por concurso: os cargos do mesmo concurso do agregador aparecem uma vez, com o nome do concurso
        foreach ($this->central->query("select * from (select distinct on (fc.familia, coalesce(fc.concurso_id, -fc.evento_id)) fc.familia, fc.evento_id, fc.concurso_id, fc.ano,
                case when c.chave like 'o:%' then c.nome else e.nome end as nome
              from diztudo.familia_concursos fc join diztudo.acervo_eventos e on e.id = fc.evento_id
              left join diztudo.concursos c on c.id = fc.concurso_id
             where fc.familia = any(?::bigint[]) order by fc.familia, coalesce(fc.concurso_id, -fc.evento_id), fc.evento_id) x order by ano desc nulls last",
            ['{' . implode(',', array_unique($familias)) . '}']) as $l) $r[(string)$l['familia']][] = $l;
        return $r;
    }
}
