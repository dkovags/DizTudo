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
                     where p.situacao = 'confirmado' and cardinality(p.chaves) > 0
                       and not exists (select 1 from unnest(p.chaves) k where split_part(k, ':', 1) <> split_part(k, ':', 2))) genericos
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

        // Agregar os pares por chave uma vez, em vez de varrer todos os pares para cada conceito.
        $canonicos = $this->db->query(<<<'SQL'
            with p as (
                select k.chave, count(*) pares
                  from diztudo.tax_prep_pares x
                  cross join lateral (select distinct unnest(x.chaves) chave) k
                 group by k.chave)
            select a.disciplina || ':' || a.codigo alias, a.nome alias_nome, a.canonico, c.nome canonico_nome,
                   coalesce(pa.pares, 0) pares_alias, coalesce(pc.pares, 0) pares_canonico
              from diztudo.tax_prep_catalogo a
              join diztudo.tax_prep_catalogo c on c.disciplina || ':' || c.codigo = a.canonico
              left join p pa on pa.chave = a.disciplina || ':' || a.codigo
              left join p pc on pc.chave = a.canonico
             where a.canonico is not null
             order by a.canonico, 1
            SQL);

        $novos = $this->db->query(<<<'SQL'
            with p as (
                select k.chave, count(*) pares, sum(x.ocorrencias) ocorrencias
                  from diztudo.tax_prep_pares x
                  cross join lateral (select distinct unnest(x.chaves) chave) k
                 group by k.chave)
            select c.disciplina, c.codigo, c.nome, coalesce(c.pai, '') pai, coalesce(pp.nome, '') pai_nome, c.papel,
                   coalesce(p.pares, 0) pares, coalesce(p.ocorrencias, 0) ocorrencias
              from diztudo.tax_prep_catalogo c
              left join diztudo.tax_prep_catalogo pp on pp.disciplina = c.disciplina and pp.codigo = c.pai
              left join p on p.chave = c.disciplina || ':' || c.codigo
             where c.origem = 'Etapa 3 (Claude)'
             order by c.disciplina, c.codigo
            SQL);

        $genericos = $this->db->query(<<<'SQL'
            select p.id, p.rotulo, p.texto, p.ocorrencias, array_to_string(p.chaves, ', ') chaves
              from diztudo.tax_prep_pares p
             where p.situacao = 'confirmado' and cardinality(p.chaves) > 0
               and not exists (select 1 from unnest(p.chaves) k where split_part(k, ':', 1) <> split_part(k, ':', 2))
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

    /** Detalhamento paginado, exclusivamente de leitura. O tipo seleciona SQL fixo, nunca texto do usuário. */
    public function detalhe(string $tipo, string $busca, int $pagina): array
    {
        [$tabela, $campos, $condicao, $pesquisa, $ordem] = match ($tipo) {
            'disciplinas' => ['diztudo.tax_prep_disciplinas d', 'd.codigo, d.nome, d.area, d.situacao', 'true', "concat_ws(' ',d.codigo,d.nome,d.area)", 'd.nome,d.codigo'],
            'conceitos', 'novos', 'aliases' => [
                'diztudo.tax_prep_catalogo c left join diztudo.tax_prep_disciplinas d on d.codigo=c.disciplina left join diztudo.tax_prep_catalogo pp on pp.disciplina=c.disciplina and pp.codigo=c.pai left join diztudo.tax_prep_catalogo ca on ca.disciplina||\':\'||ca.codigo=c.canonico',
                'c.disciplina, d.nome disciplina_nome, c.codigo, c.nome, c.papel, pp.nome assunto, c.canonico, ca.nome canonico_nome, c.situacao',
                match ($tipo) { 'novos' => "c.origem = 'Etapa 3 (Claude)'", 'aliases' => 'c.canonico is not null', default => 'true' },
                "concat_ws(' ',c.codigo,c.nome,d.nome,pp.nome,c.papel,c.canonico,ca.nome)", 'd.nome,c.nome,c.disciplina,c.codigo'],
            'confirmados', 'ocorrencias', 'homologados' => [
                'diztudo.tax_prep_pares p',
                "p.id, p.rotulo, p.texto, p.ocorrencias, array_to_string(p.chaves, ', ') chaves, p.situacao, p.homologado_em",
                match ($tipo) { 'confirmados' => "p.situacao = 'confirmado'", 'homologados' => 'p.homologado_em is not null', default => 'true' },
                "concat_ws(' ',p.rotulo,p.texto,array_to_string(p.chaves, ', '),p.situacao)", $tipo === 'ocorrencias' ? 'p.ocorrencias desc,p.id' : 'p.id'],
            'orfas' => ['diztudo.tax_prep_chaves_orfas o', 'o.id,o.rotulo,o.texto,o.chave', 'true', "concat_ws(' ',o.rotulo,o.texto,o.chave)", 'o.id,o.chave,o.rotulo,o.texto'],
            default => throw new \InvalidArgumentException('Indicador inválido.'),
        };
        $params = [];
        if ($busca !== '') {
            $condicao .= " and strpos(lower($pesquisa), lower(?)) > 0";
            $params[] = $busca;
        }
        $total = (int)($this->db->one("select count(*) total from $tabela where $condicao", $params)['total'] ?? 0);
        $limite = 30;
        $pagina = max(1, min($pagina, max(1, (int)ceil($total / $limite))));
        $offset = ($pagina - 1) * $limite;
        $linhas = $this->db->query("select $campos from $tabela where $condicao order by $ordem limit $limite offset $offset", $params);
        return ['tipo' => $tipo, 'total' => $total, 'pagina' => $pagina, 'limite' => $limite, 'linhas' => array_map([$this, 'tipar'], $linhas)];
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
