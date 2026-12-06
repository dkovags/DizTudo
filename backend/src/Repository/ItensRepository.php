<?php
declare(strict_types=1);

namespace DizTudo\Repository;

use DizTudo\Domain\RegrasQuestoes;
use DizTudo\Infra\Db\Database;

/** Questões reais com texto e gabarito (piloto), agrupadas em famílias de questões parecidas. */
final class ItensRepository
{
    public const SEMELHANCA = 0.55;   // semelhança mínima de trigramas para duas questões serem da mesma família

    public function __construct(private readonly Database $db)
    {
    }

    /** Grava as questões de um caderno (uma vez por concurso) e agrupa as novas em famílias. */
    public function gravar(array $caderno, array $itens): int
    {
        if (!$itens) return 0;
        $bases = [];
        foreach ($itens as $q) {
            if (($q['base'] ?? '') === '' || isset($bases[$q['base']])) continue;
            $h = substr(sha1($q['base']), 0, 20);
            $this->db->execute('insert into diztudo.acervo_bases (hash, texto) values (?, ?) on conflict (hash) do nothing', [$h, $q['base']]);
            $bases[$q['base']] = (string)$this->db->one('select id from diztudo.acervo_bases where hash = ?', [$h])['id'];
        }
        $antes = (int)($this->db->one('select count(*) as n from diztudo.acervo_itens where arquivo_id = ?', [$caderno['id']])['n'] ?? 0);
        foreach (array_chunk($itens, 25) as $lote) {
            $valores = [];
            $params = [];
            foreach ($lote as $q) {
                $valores[] = '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?, ?, ?, ?)';
                array_push($params, $caderno['id'], $q['n'], $caderno['banca'], $caderno['evento'], $caderno['ano'], $q['hash'], $q['disciplina'], $q['assunto'],
                    mb_substr($q['enunciado'], 0, 2000), json_encode($q['alternativas'], JSON_UNESCAPED_UNICODE), mb_substr($q['contexto'] ?? '', 0, 300) ?: null,
                    ($q['base'] ?? '') !== '' ? $bases[$q['base']] : null, $q['gabarito'] ?? null, self::busca($q['enunciado'], $q['alternativas']));
            }
            $this->db->execute('insert into diztudo.acervo_itens (arquivo_id, numero, banca, evento, ano, hash, disciplina, assunto, enunciado, alternativas,
                contexto, base_id, gabarito, busca) values ' . implode(', ', $valores) . ' on conflict do nothing', $params);
        }
        $this->agruparFamilias((string)$caderno['id']);
        return (int)($this->db->one('select count(*) as n from diztudo.acervo_itens where arquivo_id = ?', [$caderno['id']])['n'] ?? 0) - $antes;
    }

    /** Liga cada questão nova à família da questão mais parecida de outro concurso da mesma banca e disciplina. */
    public function agruparFamilias(string $arquivoId): void
    {
        $this->db->execute(
            'update diztudo.acervo_itens i set familia = coalesce((
               select f.familia from diztudo.acervo_itens f
                where f.banca = i.banca and f.disciplina = i.disciplina and f.evento <> i.evento and f.familia is not null
                  and f.busca % i.busca and similarity(f.busca, i.busca) >= ?
                order by similarity(f.busca, i.busca) desc limit 1), i.id)
             where i.arquivo_id = ? and i.familia is null', [self::SEMELHANCA, $arquivoId]);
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
        return $this->db->query("select id, descricao, tipo from diztudo.acervo_arquivos where banca = ? and evento = ? and tipo like 'gabarito%'
            and status = 'extraido' order by (tipo = 'gabarito_definitivo') desc, id", [$banca, $evento]);
    }

    /** Cadernos com questões ainda sem gabarito, para tentar de novo (no máximo a cada dois dias). */
    public function semGabarito(int $n): array
    {
        return $this->db->query("select a.id, a.banca, a.evento, a.descricao from diztudo.acervo_arquivos a
            where exists (select 1 from diztudo.acervo_itens i where i.arquivo_id = a.id and i.gabarito is null)
              and (a.gabarito_tentado_em is null or a.gabarito_tentado_em < now() - interval '2 days')
            order by a.id limit ?", [$n]);
    }

    /** @param array<int,string> $respostas número => resposta */
    public function definirGabarito(string $arquivoId, array $respostas): void
    {
        $this->db->execute('update diztudo.acervo_arquivos set gabarito_tentado_em = now() where id = ?', [$arquivoId]);
        if (!$respostas) return;
        $valores = [];
        $params = [];
        foreach ($respostas as $n => $r) { $valores[] = '(?::smallint, ?)'; array_push($params, $n, $r); }
        $params[] = $arquivoId;
        $this->db->execute('update diztudo.acervo_itens i set gabarito = v.g from (values ' . implode(', ', $valores) . ') as v(n, g)
            where i.numero = v.n and i.arquivo_id = ? and i.gabarito is null', $params);
    }

    /**
     * Candidatas para um caderno: uma questão por família (a mais recente), com a frequência da família (quantos
     * concursos diferentes cobraram algo parecido), só com gabarito válido.
     * @return list<array>
     */
    public function candidatas(string $banca, string $disciplina, ?string $assunto, ?int $desde, int $porAssunto): array
    {
        $params = [$banca, $disciplina];
        $filtro = '';
        if ($desde !== null) { $filtro .= ' and ano >= ?'; $params[] = $desde; }
        $paramsFam = $params;
        if ($assunto !== null) { $filtro .= ' and assunto = ?'; $params[] = $assunto; }
        $params = array_merge($paramsFam, $params, [$porAssunto]);
        return $this->db->query(
            "with fam as (
               select familia, count(distinct evento) as freq, max(ano) as ultimo from diztudo.acervo_itens
                where banca = ? and disciplina = ? and gabarito in ('A','B','C','D','E') " . ($desde !== null ? 'and ano >= ?' : '') . " group by familia),
             rep as (
               select distinct on (i.familia) i.id, i.familia, i.assunto, i.ano, fam.freq
                 from diztudo.acervo_itens i join fam on fam.familia = i.familia
                where i.banca = ? and i.disciplina = ? and i.gabarito in ('A','B','C','D','E') $filtro
                order by i.familia, i.ano desc nulls last, i.id desc),
             pos as (select rep.*, row_number() over (partition by assunto order by freq desc, ano desc nulls last, id desc) as pos from rep)
             select id, familia, assunto, ano, freq, pos from pos where pos <= ? order by freq desc, ano desc nulls last, id desc", $params);
    }

    /** Questões completas para mostrar, com o concurso e onde mais a família foi cobrada. @param list<string> $ids */
    public function detalhes(array $ids): array
    {
        if (!$ids) return [];
        $marcas = implode(', ', array_fill(0, count($ids), '?'));
        $linhas = $this->db->query(
            "select i.id, i.familia, i.banca, i.evento, i.ano, i.disciplina, i.assunto, i.enunciado, i.alternativas::text as alternativas,
                    i.contexto, b.texto as base, i.gabarito, e.nome as concurso,
                    (select count(distinct f.evento) from diztudo.acervo_itens f where f.familia = i.familia) as freq,
                    (select string_agg(x, ' · ') from (select distinct coalesce(e2.nome, f.evento) || coalesce(' ' || f.ano, '') as x
                       from diztudo.acervo_itens f join diztudo.acervo_eventos e2 on e2.banca = f.banca and e2.codigo = f.evento
                      where f.familia = i.familia and f.evento <> i.evento limit 6) o) as outras
               from diztudo.acervo_itens i
               join diztudo.acervo_eventos e on e.banca = i.banca and e.codigo = i.evento
               left join diztudo.acervo_bases b on b.id = i.base_id
              where i.id in ($marcas)", array_values($ids));
        $porId = [];
        foreach ($linhas as $l) $porId[(string)$l['id']] = $l;
        return array_values(array_filter(array_map(fn($id) => $porId[(string)$id] ?? null, $ids)));
    }

    /** Pesos dos assuntos de uma disciplina no período (fração das questões classificadas). @return array<string,float> */
    public function pesosAssuntos(string $banca, string $disciplina, ?int $desde): array
    {
        $params = [$banca, $disciplina];
        $filtro = '';
        if ($desde !== null) { $filtro = ' and ano >= ?'; $params[] = $desde; }
        $linhas = $this->db->query("select assunto, count(*) as n from (select distinct on (evento, hash) assunto from diztudo.acervo_questoes
            where banca = ? and disciplina = ? and assunto is not null $filtro) q group by assunto", $params);
        $total = array_sum(array_map(fn($l) => (int)$l['n'], $linhas));
        $r = [];
        foreach ($linhas as $l) $r[(string)$l['assunto']] = $total ? (int)$l['n'] / $total : 0.0;
        return $r;
    }
}
