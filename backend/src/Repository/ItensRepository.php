<?php
declare(strict_types=1);

namespace DizTudo\Repository;

use DizTudo\Domain\RegrasBases;
use DizTudo\Domain\RegrasQuestoes;
use DizTudo\Infra\Db\BasesQuestoes;
use DizTudo\Infra\Db\Database;
use DizTudo\Infra\Db\Json;

/**
 * Texto e gabarito das questões (questoes_texto, nas bases das bancas), agrupadas em famílias de questões
 * parecidas. A família tem numeração única do banco central (acervo_familia_seq), e o resumo de cada família fica no
 * central (FamiliasRepository). O id de uma questão para a interface é "<base>:<id>".
 */
final class ItensRepository
{
    public const SEMELHANCA = 0.55;   // semelhança mínima de trigramas para duas questões serem da mesma família

    private readonly BasesQuestoes $bases;
    private readonly FamiliasRepository $familias;

    public function __construct(private readonly Database $db, ?BasesQuestoes $bases = null)
    {
        $this->bases = $bases ?? new BasesQuestoes(fn() => [], fn() => null);
        $this->familias = new FamiliasRepository($db, $this->bases);
    }

    public function familias(): FamiliasRepository
    {
        return $this->familias;
    }

    private function enunciadoArmazenado(string $texto): string
    {
        $limite = 8000;
        if (mb_strlen($texto) <= $limite) return $texto;
        $marcador = "\n[Enunciado truncado]";
        return mb_substr($texto, 0, $limite - mb_strlen($marcador)) . $marcador;
    }

    /**
     * Grava o texto das questões de um caderno (já gravado em questoes) e agrupa as novas em famílias. A mesma questão
     * em cadernos de cargos diferentes do mesmo concurso tem texto uma vez só.
     */
    public function gravar(array $caderno, array $itens, Database $base): int
    {
        if (!$itens) return 0;
        $ids = [];
        foreach ($itens as $q) {
            if (($q['base'] ?? '') === '' || isset($ids[$q['base']])) continue;
            $h = substr(sha1($q['base']), 0, 20);
            // numa ida só: grava se for novo e devolve o id (novo ou já existente)
            $ids[$q['base']] = (string)$base->one('with i as (insert into diztudo.textos_base (hash, texto) values (?, ?) on conflict (hash) do nothing returning id)
                select id from i union all select id from diztudo.textos_base where hash = ? limit 1', [$h, $q['base'], $h])['id'];
        }
        $novos = 0;
        foreach (array_chunk($itens, 50) as $lote) {
            $json = Json::codificar(array_map(fn($q) => [
                'n' => (int)$q['n'], 'e' => $this->enunciadoArmazenado($q['enunciado']), 'a' => array_values($q['alternativas']),
                'c' => mb_substr($q['contexto'] ?? '', 0, 300) ?: null, 'b' => ($q['base'] ?? '') !== '' ? (int)$ids[$q['base']] : null,
                'g' => RegrasQuestoes::resposta($q['gabarito'] ?? null), 'f' => $q['gabarito_fonte'] ?? null,
                'p' => RegrasQuestoes::resposta($q['gabarito_preliminar'] ?? null),
            ], $lote));
            $novos += (int)($base->one(
                'with ins as (
                   insert into diztudo.questoes_texto (questao_id, enunciado, alternativas, contexto, base_id)
                   select distinct on (q.hash) q.id, x.e, x.a, x.c, x.b
                     from jsonb_to_recordset(?::jsonb) as x(n smallint, e text, a jsonb, c text, b bigint, g text, f text, p text)
                     join diztudo.questoes q on q.arquivo_id = ? and q.numero = x.n
                    where not exists (select 1 from diztudo.questoes q2 join diztudo.questoes_texto t2 on t2.questao_id = q2.id
                                       where q2.concurso_id = q.concurso_id and q2.hash = q.hash)
                    order by q.hash, q.numero
                   on conflict (questao_id) do nothing returning 1)
                 select count(*) as n from ins', [$json, $caderno['id']])['n'] ?? 0);
            // gabarito nas tabelas por fonte (bancas/008), na questão que guarda o texto
            $base->query('select diztudo.gravar_gabarito(t.questao_id, coalesce(x.f, \'gabarito\'), x.g), diztudo.gravar_gabarito(t.questao_id, \'preliminar\', x.p)
                  from jsonb_to_recordset(?::jsonb) as x(n smallint, g text, f text, p text)
                  join diztudo.questoes q on q.arquivo_id = ? and q.numero = x.n
                  join diztudo.questoes_texto t on t.questao_id = q.id
                 where x.g is not null or x.p is not null', [$json, $caderno['id']]);
        }
        $this->agruparFamilias($caderno, $base);
        return $novos;
    }

    /**
     * Liga cada questão nova do caderno à família da questão mais parecida de outro concurso da mesma banca e
     * disciplina, procurando em todas as bases da banca; sem parecida, a questão abre uma família nova (número do
     * central). Depois refaz o resumo das famílias tocadas no central. Questão ainda sem disciplina (carregada antes da
     * classificação) fica sem família, e por isso fora do estudo, até ser classificada.
     */
    public function agruparFamilias(array $caderno, Database $base): void
    {
        $novas = $base->query('select t.questao_id as id, k.disciplina, diztudo.busca(t.enunciado, t.alternativas) as busca from diztudo.questoes_texto t
            join diztudo.questoes q on q.id = t.questao_id join diztudo.classificacoes k on k.questao_id = q.id
            where q.arquivo_id = ? and t.familia is null', [$caderno['id']]);
        if (!$novas) return;
        $consulta = Json::codificar(array_map(fn($l) => ['i' => (int)$l['id'], 'd' => $l['disciplina'], 'b' => $l['busca']], $novas));
        $melhor = [];   // id da nova => [semelhança, família]
        $bancoBases = $this->bases->daBanca((string)$caderno['banca']);
        if (!in_array($base, $bancoBases, true)) $bancoBases['atual'] = $base;
        foreach ($bancoBases as $b) {
            foreach ($b->query(
                "select n.i, m.familia, m.s from jsonb_to_recordset(?::jsonb) as n(i bigint, d text, b text)
                   cross join lateral (
                     select t.familia, similarity(diztudo.busca(t.enunciado, t.alternativas), n.b) as s
                       from diztudo.questoes_texto t join diztudo.questoes q on q.id = t.questao_id join diztudo.cadernos c on c.arquivo_id = q.arquivo_id
                       join diztudo.classificacoes k on k.questao_id = q.id
                      where c.banca = ? and k.disciplina = n.d and q.concurso_id <> ? and t.familia is not null
                        and diztudo.busca(t.enunciado, t.alternativas) % n.b
                      order by s desc limit 1) m
                  where m.s >= ?",
                [$consulta, $caderno['banca'], (int)$caderno['concurso_id'], self::SEMELHANCA]) as $m) {
                $i = (string)$m['i'];
                if (!isset($melhor[$i]) || (float)$m['s'] > $melhor[$i][0]) $melhor[$i] = [(float)$m['s'], (string)$m['familia']];
            }
        }
        $semFamilia = array_values(array_filter(array_map(fn($l) => (string)$l['id'], $novas), fn($i) => !isset($melhor[$i])));
        if ($semFamilia) {
            $numeros = $this->db->query('select nextval(\'diztudo.acervo_familia_seq\') as f from generate_series(1, ?)', [count($semFamilia)]);
            foreach ($semFamilia as $k => $i) $melhor[$i] = [0.0, (string)$numeros[$k]['f']];
        }
        foreach (array_chunk($melhor, 200, true) as $parte) {
            $valores = [];
            $params = [];
            foreach ($parte as $i => [, $f]) { $valores[] = '(?::bigint, ?::bigint)'; array_push($params, (string)$i, $f); }
            $base->execute('update diztudo.questoes_texto t set familia = v.f from (values ' . implode(', ', $valores) . ') as v(i, f)
                where t.questao_id = v.i and t.familia is null', $params);
        }
        $this->familias->atualizar((string)$caderno['banca'], array_map(fn($x) => $x[1], $melhor));
    }

    /** Arquivos de gabarito já com texto, do mesmo concurso (definitivos primeiro). */
    public function gabaritos(string $banca, string $evento): array
    {
        return $this->db->query("select a.id, a.descricao, a.tipo from diztudo.acervo_arquivos a join diztudo.fila_texto t on t.arquivo_id = a.id
            where a.banca = ? and a.evento = ? and a.categoria = 'gabarito' and a.tipo <> 'padrao_resposta' and t.situacao = 'extraido'
            order by (a.tipo = 'gabarito_definitivo') desc, a.id", [$banca, $evento]);
    }

    /** Cadernos com questões ainda sem gabarito, ou só com o preliminar, para tentar de novo (no máximo a cada dois dias). */
    public function semGabarito(int $n): array
    {
        $ids = [];
        foreach ($this->bases->todas() as $b) {
            // sem definitivo nem gabarito sem indicação (bancas/008): só o preliminar ou nenhum
            foreach ($b->query('select distinct q.arquivo_id from diztudo.questoes_texto t join diztudo.questoes q on q.id = t.questao_id
                where not exists (select 1 from diztudo.gabarito_definitivo d where d.questao_id = t.questao_id)
                  and not exists (select 1 from diztudo.gabarito_sem_indicacao s where s.questao_id = t.questao_id) limit 500') as $l) $ids[] = (int)$l['arquivo_id'];
        }
        if (!$ids) return [];
        return $this->db->query("select a.id, a.banca, a.evento, a.descricao, q.base as questoes_base from diztudo.acervo_arquivos a
            join diztudo.fila_questoes q on q.arquivo_id = a.id
            where a.id = any(?::bigint[]) and q.base is not null
              and (q.gabarito_tentado_em is null or q.gabarito_tentado_em < now() - interval '2 days')
            order by a.id limit ?", ['{' . implode(',', array_unique($ids)) . '}', $n]);
    }

    /**
     * Grava o gabarito encontrado depois, cada fonte na sua tabela (definitivo, preliminar ou sem indicação, bancas/008);
     * a resposta em uso sai da visão gabarito_vigente.
     * @param array<int, array{gabarito:?string, gabarito_fonte:?string, gabarito_preliminar:?string}|string> $respostas número => resposta
     */
    public function definirGabarito(string $arquivoId, array $respostas, ?string $baseId): void
    {
        $this->db->execute('update diztudo.fila_questoes set gabarito_tentado_em = now() where arquivo_id = ?', [$arquivoId]);
        $base = $baseId !== null ? $this->bases->db($baseId) : null;
        if (!$respostas || !$base) return;
        $valores = [];
        $params = [];
        foreach ($respostas as $n => $r) {
            if (!is_array($r)) $r = ['gabarito' => $r, 'gabarito_fonte' => 'gabarito', 'gabarito_preliminar' => null];
            $g = RegrasQuestoes::resposta($r['gabarito'] ?? null);
            $p = RegrasQuestoes::resposta($r['gabarito_preliminar'] ?? null);
            if ($g === null && $p === null) continue;
            $valores[] = '(?::smallint, ?, ?, ?)';
            array_push($params, $n, $g, $g !== null ? ($r['gabarito_fonte'] ?? 'gabarito') : null, $p);
        }
        if (!$valores) return;
        $params[] = $arquivoId;
        // cada fonte na sua tabela (bancas/008): o definitivo não apaga o preliminar, e a banca que não publica o preliminar
        // simplesmente não tem linha nele
        $base->query('select diztudo.gravar_gabarito(t.questao_id, v.f, v.g), diztudo.gravar_gabarito(t.questao_id, \'preliminar\', v.p)
              from (values ' . implode(', ', $valores) . ') as v(n, g, f, p)
              join diztudo.questoes q on q.numero = v.n and q.arquivo_id = ?
              join diztudo.questoes_texto t on t.questao_id = q.id', $params);
        // o gabarito muda a questão representante das famílias do caderno
        $fams = $base->query('select distinct t.familia, c.banca from diztudo.questoes_texto t join diztudo.questoes q on q.id = t.questao_id
            join diztudo.cadernos c on c.arquivo_id = q.arquivo_id where q.arquivo_id = ? and t.familia is not null', [$arquivoId]);
        if ($fams) $this->familias->atualizar((string)$fams[0]['banca'], array_column($fams, 'familia'));
    }

    /**
     * Candidatas para um caderno, pelo resumo do central: uma questão por família (a representante), com a frequência
     * da família no período (quantos concursos cobraram algo parecido), só com gabarito válido.
     * @return list<array{id:string, familia:string, assunto:?string, ano:?int, freq:int, pos:int}>
     */
    public function candidatas(string $banca, string $disciplina, ?string $assunto, ?int $desde, int $porAssunto): array
    {
        return $this->familias->candidatas($banca, $disciplina, $assunto, $desde, $porAssunto);
    }

    /** Questões completas para mostrar, com o concurso e onde mais a família foi cobrada. @param list<string> $ids "<base>:<id>" */
    public function detalhes(array $ids): array
    {
        $porBase = [];
        foreach ($ids as $id) if ($p = RegrasBases::lerId($id)) $porBase[$p[0]][] = $p[1];
        $linhas = [];
        foreach ($porBase as $baseId => $nums) {
            $b = $this->bases->db($baseId);
            if (!$b) continue;
            foreach ($b->query("select q.id, t.familia, c.banca, c.evento_id, c.concurso_id, c.ano, k.disciplina, k.assunto, q.bloco, t.enunciado,
                    t.alternativas::text as alternativas, t.contexto, x.texto as base, g.resposta as gabarito, g.fonte as gabarito_fonte,
                    g.preliminar as gabarito_preliminar, coalesce(g.alterada, false) as gabarito_alterado
                  from diztudo.questoes q join diztudo.questoes_texto t on t.questao_id = q.id
                  join diztudo.cadernos c on c.arquivo_id = q.arquivo_id left join diztudo.textos_base x on x.id = t.base_id
                  left join diztudo.gabarito_vigente g on g.questao_id = q.id left join diztudo.classificacoes k on k.questao_id = q.id
                 where q.id = any(?::bigint[])", ['{' . implode(',', $nums) . '}']) as $l) {
                $l['id'] = "$baseId:{$l['id']}";
                $linhas[$l['id']] = $l;
            }
        }
        // onde cada família foi cobrada e o nome dos concursos: só o central
        $concursos = $this->familias->concursos(array_values(array_filter(array_map(fn($l) => (string)$l['familia'], $linhas))));
        $saida = [];
        foreach ($ids as $id) {
            if (!isset($linhas[$id])) continue;
            $l = $linhas[$id];
            $occ = $concursos[(string)$l['familia']] ?? [];
            $doConcurso = fn($o) => (string)($o['concurso_id'] ?? '') === (string)$l['concurso_id'] || (string)$o['evento_id'] === (string)$l['evento_id'];
            $proprio = array_values(array_filter($occ, $doConcurso));
            $outras = [];
            foreach ($occ as $o) if (!$doConcurso($o) && count($outras) < 6) $outras[] = $o['nome'] . ($o['ano'] !== null ? " {$o['ano']}" : '');
            $saida[] = $l + ['concurso' => $proprio[0]['nome'] ?? null, 'freq' => max(1, count($occ)), 'outras' => $outras ? implode(' · ', $outras) : null];
        }
        return $saida;
    }
}
