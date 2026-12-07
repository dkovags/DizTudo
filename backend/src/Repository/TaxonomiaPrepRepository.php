<?php
declare(strict_types=1);

namespace DizTudo\Repository;

use DizTudo\Infra\Db\Database;

/** Leitura da taxonomia em preparação (diztudo.tax_prep_*, migrações 036 e 037) para o painel de homologação. */
final class TaxonomiaPrepRepository
{
    private const NUMEROS = ['disciplinas', 'conceitos', 'folhas', 'novos', 'aliases', 'pares_confirmados', 'pares', 'ocorrencias',
        'orfas', 'homologados', 'genericos', 'pais', 'pares_etapa3', 'pares_nivel_disc', 'pares_alias', 'pares_canonico'];

    public function __construct(private readonly Database $db)
    {
    }

    /** @return array{totais:array<string,int>, disciplinas:list<array>, canonicos:list<array>, novos:list<array>, genericos:list<array>} */
    public function painel(): array
    {
        $totais = $this->db->one(<<<'SQL'
            select (select count(*) from diztudo.tax_prep_disciplinas) disciplinas,
                   (select count(*) from diztudo.tax_prep_catalogo) conceitos,
                   (select count(*) from diztudo.tax_prep_catalogo where papel = 'Folha') folhas,
                   (select count(*) from diztudo.tax_prep_catalogo where origem = 'Etapa 3 (Claude)') novos,
                   (select count(*) from diztudo.tax_prep_catalogo where canonico is not null) aliases,
                   (select count(*) from diztudo.tax_prep_pares where situacao = 'confirmado') pares_confirmados,
                   (select count(*) from diztudo.tax_prep_pares) pares,
                   (select coalesce(sum(ocorrencias), 0) from diztudo.tax_prep_pares) ocorrencias,
                   (select count(*) from diztudo.tax_prep_chaves_orfas) orfas,
                   (select count(*) from diztudo.tax_prep_pares where homologado_em is not null) homologados,
                   (select count(*) from diztudo.tax_prep_pares p
                     where not exists (select 1 from unnest(p.chaves) k where split_part(k, ':', 1) <> split_part(k, ':', 2))) genericos
            SQL) ?? [];

        $disciplinas = $this->db->query(<<<'SQL'
            with c as (
                select disciplina, count(*) filter (where papel = 'Pai') pais, count(*) filter (where papel = 'Folha') folhas,
                       count(*) filter (where origem = 'Etapa 3 (Claude)') novos, count(*) filter (where canonico is not null) aliases
                  from diztudo.tax_prep_catalogo group by 1),
            p as (
                select split_part(k, ':', 1) disciplina, count(distinct p.id) pares, sum(p.ocorrencias) ocorrencias,
                       count(distinct p.id) filter (where p.etapa = 3) pares_etapa3,
                       count(distinct p.id) filter (where split_part(k, ':', 1) = split_part(k, ':', 2)) pares_nivel_disc
                  from diztudo.tax_prep_pares p cross join unnest(p.chaves) k
                 where p.situacao = 'confirmado' group by 1)
            select d.codigo, d.nome, coalesce(d.area, '') area, d.situacao, coalesce(d.origem, '') origem,
                   coalesce(c.pais, 0) pais, coalesce(c.folhas, 0) folhas, coalesce(c.novos, 0) novos, coalesce(c.aliases, 0) aliases,
                   coalesce(p.pares, 0) pares, coalesce(p.ocorrencias, 0) ocorrencias, coalesce(p.pares_etapa3, 0) pares_etapa3,
                   coalesce(p.pares_nivel_disc, 0) pares_nivel_disc
              from diztudo.tax_prep_disciplinas d
              left join c on c.disciplina = d.codigo
              left join p on p.disciplina = d.codigo
             order by coalesce(p.ocorrencias, 0) desc, d.codigo
            SQL);

        $canonicos = $this->db->query(<<<'SQL'
            select a.disciplina || ':' || a.codigo alias, a.nome alias_nome, a.canonico, c.nome canonico_nome,
                   (select count(*) from diztudo.tax_prep_pares p where a.disciplina || ':' || a.codigo = any(p.chaves)) pares_alias,
                   (select count(*) from diztudo.tax_prep_pares p where a.canonico = any(p.chaves)) pares_canonico
              from diztudo.tax_prep_catalogo a
              join diztudo.tax_prep_catalogo c on c.disciplina || ':' || c.codigo = a.canonico
             where a.canonico is not null
             order by a.canonico, 1
            SQL);

        $novos = $this->db->query(<<<'SQL'
            select c.disciplina, c.codigo, c.nome, coalesce(c.pai, '') pai, coalesce(pp.nome, '') pai_nome, c.papel,
                   count(p.id) pares, coalesce(sum(p.ocorrencias), 0) ocorrencias
              from diztudo.tax_prep_catalogo c
              left join diztudo.tax_prep_catalogo pp on pp.disciplina = c.disciplina and pp.codigo = c.pai
              left join diztudo.tax_prep_pares p on c.disciplina || ':' || c.codigo = any(p.chaves)
             where c.origem = 'Etapa 3 (Claude)'
             group by c.disciplina, c.codigo, c.nome, c.pai, pp.nome, c.papel
             order by c.disciplina, c.codigo
            SQL);

        $genericos = $this->db->query(<<<'SQL'
            select p.id, p.rotulo, p.texto, p.ocorrencias, array_to_string(p.chaves, ', ') chaves
              from diztudo.tax_prep_pares p
             where not exists (select 1 from unnest(p.chaves) k where split_part(k, ':', 1) <> split_part(k, ':', 2))
             order by p.ocorrencias desc, p.id
            SQL);

        return [
            'totais' => $this->tipar($totais),
            'disciplinas' => array_map([$this, 'tipar'], $disciplinas),
            'canonicos' => array_map([$this, 'tipar'], $canonicos),
            'novos' => array_map([$this, 'tipar'], $novos),
            'genericos' => array_map(fn($l) => ['id' => (int)$l['id']] + $this->tipar($l), $genericos),
        ];
    }

    /** O banco pode devolver contagens como texto: converte as colunas numéricas conhecidas. */
    private function tipar(array $l): array
    {
        foreach ($l as $k => $v) {
            if (in_array($k, self::NUMEROS, true) && $v !== null) $l[$k] = (int)$v;
        }
        return $l;
    }
}
