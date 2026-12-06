<?php
declare(strict_types=1);

namespace DizTudo\Repository;

use DizTudo\Domain\RegrasBases;
use DizTudo\Domain\RegrasQuestoes;
use DizTudo\Infra\Db\BasesQuestoes;
use DizTudo\Infra\Db\Database;
use DizTudo\Infra\Db\Json;

/**
 * Questões reais com texto e gabarito (piloto), nas bases das bancas, agrupadas em famílias de questões parecidas.
 * A família tem numeração única do banco central (acervo_familia_seq), então questões parecidas em bases diferentes
 * da mesma banca (a Cebraspe tem duas) ficam na mesma família. O id de uma questão para a interface é "<base>:<id>".
 */
final class ItensRepository
{
    public const SEMELHANCA = 0.55;   // semelhança mínima de trigramas para duas questões serem da mesma família

    private readonly BasesQuestoes $bases;

    public function __construct(private readonly Database $db, ?BasesQuestoes $bases = null)
    {
        $this->bases = $bases ?? new BasesQuestoes(fn() => [], fn() => null);
    }

    /** Grava as questões de um caderno na base (uma vez por concurso) e agrupa as novas em famílias. */
    public function gravar(array $caderno, array $itens, Database $base): int
    {
        if (!$itens) return 0;
        $ids = [];
        foreach ($itens as $q) {
            if (($q['base'] ?? '') === '' || isset($ids[$q['base']])) continue;
            $h = substr(sha1($q['base']), 0, 20);
            $base->execute('insert into diztudo.acervo_bases (hash, texto) values (?, ?) on conflict (hash) do nothing', [$h, $q['base']]);
            $ids[$q['base']] = (string)$base->one('select id from diztudo.acervo_bases where hash = ?', [$h])['id'];
        }
        $antes = (int)($base->one('select count(*) as n from diztudo.acervo_itens where arquivo_id = ?', [$caderno['id']])['n'] ?? 0);
        foreach (array_chunk($itens, 25) as $lote) {
            $valores = [];
            $params = [];
            foreach ($lote as $q) {
                $valores[] = '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?, ?, ?, ?, ?)';
                array_push($params, $caderno['id'], $q['n'], $caderno['banca'], $caderno['evento'], $caderno['ano'], $q['hash'], $q['disciplina'], $q['assunto'],
                    mb_substr($q['enunciado'], 0, 2000), json_encode($q['alternativas'], JSON_UNESCAPED_UNICODE), mb_substr($q['contexto'] ?? '', 0, 300) ?: null,
                    ($q['base'] ?? '') !== '' ? $ids[$q['base']] : null, $q['gabarito'] ?? null, self::busca($q['enunciado'], $q['alternativas']), $q['bloco'] ?? null);
            }
            $base->execute('insert into diztudo.acervo_itens (arquivo_id, numero, banca, evento, ano, hash, disciplina, assunto, enunciado, alternativas,
                contexto, base_id, gabarito, busca, bloco) values ' . implode(', ', $valores) . ' on conflict do nothing', $params);
        }
        $this->agruparFamilias($caderno, $base);
        return (int)($base->one('select count(*) as n from diztudo.acervo_itens where arquivo_id = ?', [$caderno['id']])['n'] ?? 0) - $antes;
    }

    /**
     * Liga cada questão nova do caderno à família da questão mais parecida de outro concurso da mesma banca e
     * disciplina, procurando em todas as bases da banca; sem parecida, a questão abre uma família nova (número do central).
     */
    public function agruparFamilias(array $caderno, Database $base): void
    {
        $novas = $base->query('select id, disciplina, busca from diztudo.acervo_itens where arquivo_id = ? and familia is null', [$caderno['id']]);
        if (!$novas) return;
        $consulta = Json::codificar(array_map(fn($l) => ['i' => (int)$l['id'], 'd' => $l['disciplina'], 'b' => $l['busca']], $novas));
        $melhor = [];   // id da nova => [semelhança, família]
        $bancoBases = $this->bases->daBanca((string)$caderno['banca']);
        if (!in_array($base, $bancoBases, true)) $bancoBases['atual'] = $base;
        foreach ($bancoBases as $b) {
            foreach ($b->query(
                "select n.i, m.familia, m.s from jsonb_to_recordset(?::jsonb) as n(i bigint, d text, b text)
                   cross join lateral (
                     select f.familia, similarity(f.busca, n.b) as s from diztudo.acervo_itens f
                      where f.banca = ? and f.disciplina = n.d and f.evento <> ? and f.familia is not null
                        and f.busca % n.b and similarity(f.busca, n.b) >= ?
                      order by s desc limit 1) m",
                [$consulta, $caderno['banca'], $caderno['evento'], self::SEMELHANCA]) as $m) {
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
            $base->execute('update diztudo.acervo_itens i set familia = v.f from (values ' . implode(', ', $valores) . ') as v(i, f)
                where i.id = v.i and i.familia is null', $params);
        }
    }

    /** Texto normalizado para comparar questões: sem acentos, pontuação e números de item. */
    public static function busca(string $enunciado, array $alternativas): string
    {
        $t = RegrasQuestoes::dobrarTexto($enunciado . ' ' . implode(' ', $alternativas));
        return mb_substr($t, 0, 500);
    }

    /** Arquivos de gabarito já com texto, do mesmo concurso (definitivos primeiro). */
    public function gabaritos(string $banca, string $evento): array
    {
        return $this->db->query("select id, descricao, tipo from diztudo.acervo_arquivos where banca = ? and evento = ? and categoria = 'gabarito'
            and tipo <> 'padrao_resposta' and status = 'extraido' order by (tipo = 'gabarito_definitivo') desc, id", [$banca, $evento]);
    }

    /** Cadernos com questões ainda sem gabarito, para tentar de novo (no máximo a cada dois dias). */
    public function semGabarito(int $n): array
    {
        $ids = [];
        foreach ($this->bases->todas() as $b) {
            foreach ($b->query('select distinct arquivo_id from diztudo.acervo_itens where gabarito is null limit 500') as $l) $ids[] = (int)$l['arquivo_id'];
        }
        if (!$ids) return [];
        return $this->db->query("select a.id, a.banca, a.evento, a.descricao, a.questoes_base from diztudo.acervo_arquivos a
            where a.id = any(?::bigint[]) and a.questoes_base is not null
              and (a.gabarito_tentado_em is null or a.gabarito_tentado_em < now() - interval '2 days')
            order by a.id limit ?", ['{' . implode(',', array_unique($ids)) . '}', $n]);
    }

    /** @param array<int,string> $respostas número => resposta */
    public function definirGabarito(string $arquivoId, array $respostas, ?string $baseId): void
    {
        $this->db->execute('update diztudo.acervo_arquivos set gabarito_tentado_em = now() where id = ?', [$arquivoId]);
        $base = $baseId !== null ? $this->bases->db($baseId) : null;
        if (!$respostas || !$base) return;
        $valores = [];
        $params = [];
        foreach ($respostas as $n => $r) { $valores[] = '(?::smallint, ?)'; array_push($params, $n, $r); }
        $params[] = $arquivoId;
        $base->execute('update diztudo.acervo_itens i set gabarito = v.g from (values ' . implode(', ', $valores) . ') as v(n, g)
            where i.numero = v.n and i.arquivo_id = ? and i.gabarito is null', $params);
    }

    /**
     * Candidatas para um caderno: uma questão por família (a mais recente), com a frequência da família (quantos
     * concursos diferentes cobraram algo parecido, somando as bases da banca), só com gabarito válido.
     * @return list<array{id:string, familia:string, assunto:?string, ano:?int, freq:int, pos:int}>
     */
    public function candidatas(string $banca, string $disciplina, ?string $assunto, ?int $desde, int $porAssunto): array
    {
        $porBase = [];
        foreach ($this->bases->daBanca($banca) as $id => $b) {
            $params = [$banca, $disciplina];
            $filtro = '';
            if ($desde !== null) { $filtro .= ' and ano >= ?'; $params[] = $desde; }
            $fams = $b->query("select familia, count(distinct evento) as freq from diztudo.acervo_itens
                where banca = ? and disciplina = ? and familia is not null and gabarito in ('A','B','C','D','E') $filtro group by familia", $params);
            if ($assunto !== null) { $filtro .= ' and assunto = ?'; $params[] = $assunto; }
            $reps = $b->query("select distinct on (familia) id, familia, assunto, ano from diztudo.acervo_itens
                where banca = ? and disciplina = ? and familia is not null and gabarito in ('A','B','C','D','E') $filtro
                order by familia, ano desc nulls last, id desc", $params);
            $porBase[$id] = ['fams' => $fams, 'reps' => $reps];
        }
        return RegrasBases::juntarCandidatas($porBase, $porAssunto);
    }

    /** Questões completas para mostrar, com o concurso e onde mais a família foi cobrada. @param list<string> $ids "<base>:<id>" */
    public function detalhes(array $ids): array
    {
        $porBase = [];
        foreach ($ids as $id) if ($p = RegrasBases::lerId($id)) $porBase[$p[0]][] = $p[1];
        $linhas = [];
        $familias = [];
        foreach ($porBase as $baseId => $nums) {
            $b = $this->bases->db($baseId);
            if (!$b) continue;
            foreach ($b->query("select i.id, i.familia, i.banca, i.evento, i.ano, i.disciplina, i.assunto, i.bloco, i.enunciado, i.alternativas::text as alternativas,
                    i.contexto, x.texto as base, i.gabarito
                  from diztudo.acervo_itens i left join diztudo.acervo_bases x on x.id = i.base_id
                 where i.id = any(?::bigint[])", ['{' . implode(',', $nums) . '}']) as $l) {
                $l['id'] = "$baseId:{$l['id']}";
                $linhas[$l['id']] = $l;
                $familias[(string)$l['banca']][(string)$l['familia']] = true;
            }
        }
        // onde cada família foi cobrada, em todas as bases da banca
        $ocorrencias = [];   // família => [evento => ano]
        foreach ($familias as $banca => $fams) {
            foreach ($this->bases->daBanca($banca) as $b) {
                foreach ($b->query('select distinct familia, evento, ano from diztudo.acervo_itens where familia = any(?::bigint[])',
                    ['{' . implode(',', array_keys($fams)) . '}']) as $o) $ocorrencias[(string)$o['familia']][(string)$o['evento']] = $o['ano'];
            }
        }
        $nomes = $this->nomesConcursos($linhas, $ocorrencias);
        $saida = [];
        foreach ($ids as $id) {
            if (!isset($linhas[$id])) continue;
            $l = $linhas[$id];
            $occ = $ocorrencias[(string)$l['familia']] ?? [];
            $outras = [];
            foreach ($occ as $ev => $ano) if ($ev !== $l['evento'] && count($outras) < 6) $outras[] = ($nomes["{$l['banca']}|$ev"] ?? $ev) . ($ano !== null ? " $ano" : '');
            $saida[] = $l + ['concurso' => $nomes["{$l['banca']}|{$l['evento']}"] ?? $l['evento'], 'freq' => max(1, count($occ)), 'outras' => $outras ? implode(' · ', $outras) : null];
        }
        return $saida;
    }

    /** Nomes dos concursos (banco central). @return array<string,string> "banca|evento" => nome */
    private function nomesConcursos(array $linhas, array $ocorrencias): array
    {
        $pares = [];
        foreach ($linhas as $l) {
            $pares[$l['banca'] . '|' . $l['evento']] = [$l['banca'], $l['evento']];
            foreach (array_keys($ocorrencias[(string)$l['familia']] ?? []) as $ev) $pares[$l['banca'] . '|' . $ev] = [$l['banca'], (string)$ev];
        }
        if (!$pares) return [];
        $r = [];
        foreach ($this->db->query('select banca, codigo, nome from diztudo.acervo_eventos where (banca || \'|\' || codigo) = any(?::text[])',
            ['{' . implode(',', array_map(fn($k) => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $k) . '"', array_keys($pares))) . '}']) as $e) {
            $r[$e['banca'] . '|' . $e['codigo']] = (string)$e['nome'];
        }
        return $r;
    }
}
