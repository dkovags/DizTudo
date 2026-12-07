<?php
declare(strict_types=1);

namespace DizTudo\Repository;

use DizTudo\Infra\Db\Database;

/**
 * Fila da etapa de separação das questões (sem IA): cadernos de prova objetiva com texto extraído que ainda não foram
 * separados, e o registro do que a separação apurou em fila_questoes (migração 031).
 */
final class SeparacaoRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Próximos cadernos a separar, os concursos mais recentes primeiro. $bancas: só estas (null = todas).
     * @return list<array{id:string, banca:string, evento:string, evento_id:string, descricao:?string, nome_arquivo:string, ano:?int}>
     */
    public function pendentes(int $n, ?array $bancas = null): array
    {
        return $this->db->query(
            "select a.id, a.banca, a.evento, e.id as evento_id, a.descricao, a.nome_arquivo, e.ano
               from diztudo.acervo_arquivos a
               join diztudo.acervo_eventos e on e.banca = a.banca and e.codigo = a.evento
               join diztudo.fila_texto t on t.arquivo_id = a.id and t.situacao = 'extraido'
               left join diztudo.fila_questoes q on q.arquivo_id = a.id
              where a.tipo = 'prova_objetiva' and (q.arquivo_id is null or (q.situacao = 'pendente' and q.separado_em is null))
                and (?::text is null or a.banca = any(string_to_array(?::text, ',')))
              order by e.ano desc nulls last, a.id desc limit ?",
            [$bancas ? implode(',', $bancas) : null, $bancas ? implode(',', $bancas) : null, $n]);
    }

    /** Cargos do evento do caderno (id => nome), para o nível do cargo. @return array<string, string> */
    public function cargos(string $eventoId): array
    {
        $r = [];
        foreach ($this->db->query('select id, nome from diztudo.cargos where evento_id = ?::bigint order by id', [$eventoId]) as $l) $r[(string)$l['id']] = (string)$l['nome'];
        return $r;
    }

    /** @param list<string> $problemas */
    public function registrar(string $arquivoId, string $situacao, ?string $formato, ?string $nivel, int $questoes, array $problemas, ?int $comGabarito): void
    {
        $lista = '{' . implode(',', array_map(fn($p) => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $p) . '"', $problemas)) . '}';
        $this->db->execute(
            "insert into diztudo.fila_questoes (arquivo_id, situacao, formato, nivel, questoes, problemas, com_gabarito, separado_em)
             values (?, ?, ?, ?, ?, ?::text[], ?, now())
             on conflict (arquivo_id) do update set situacao = excluded.situacao, formato = excluded.formato, nivel = excluded.nivel,
               questoes = excluded.questoes, problemas = excluded.problemas, com_gabarito = excluded.com_gabarito,
               separado_em = now(), atualizado_em = now()
             where diztudo.fila_questoes.situacao in ('pendente', 'separado', 'revisar', 'sem_questoes')",
            [$arquivoId, $situacao, $formato, $nivel, min($questoes, 32767), $lista, $comGabarito]);
    }

    /**
     * Relatório da separação por banca: quantos cadernos em cada situação, por formato e nível, e os problemas mais comuns.
     * @return list<array<string, mixed>>
     */
    public function relatorio(): array
    {
        return $this->db->query(
            "with c as (
               select a.banca, q.situacao, q.formato, q.nivel, q.questoes, q.problemas, q.com_gabarito
                 from diztudo.acervo_arquivos a
                 join diztudo.fila_texto t on t.arquivo_id = a.id and t.situacao = 'extraido'
                 left join diztudo.fila_questoes q on q.arquivo_id = a.id
                where a.tipo = 'prova_objetiva')
             select banca, count(*) as cadernos,
                    count(*) filter (where situacao is null or (situacao = 'pendente')) as pendentes,
                    count(*) filter (where situacao = 'separado') as separados,
                    count(*) filter (where situacao = 'revisar') as revisar,
                    count(*) filter (where situacao = 'sem_questoes') as sem_questoes,
                    count(*) filter (where situacao = 'classificado') as classificados,
                    coalesce(sum(questoes) filter (where situacao in ('separado', 'classificado')), 0) as questoes,
                    count(*) filter (where formato = 'certo_errado') as certo_errado,
                    count(*) filter (where formato = 'multipla') as multipla,
                    count(*) filter (where formato = 'misto') as misto,
                    count(*) filter (where nivel is not null) as com_nivel,
                    count(*) filter (where com_gabarito > 0) as com_gabarito,
                    (select string_agg(p || ' ' || n, ', ' order by n desc) from (
                        select split_part(x, ':', 1) as p, count(*) as n from c c2, unnest(c2.problemas) x
                         where c2.banca = c.banca group by 1 order by 2 desc limit 4) y) as problemas
               from c group by banca order by count(*) desc");
    }
}
