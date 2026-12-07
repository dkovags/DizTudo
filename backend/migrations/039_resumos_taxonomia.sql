-- PD0022. Os resumos contam os vínculos ativos dos tópicos pela chave canônica.
begin;

create view diztudo.edital_topicos_resumo as
select t.id as topico_id, t.conteudo_id,
       case when v.topico_id is not null then v.disciplina
            else coalesce(t.disciplina, c.disciplina, '') end as disciplina,
       coalesce(case when v.topico_id is not null then v.assunto else t.assunto end, '') as assunto
from diztudo.edital_topicos t
join diztudo.edital_conteudos c on c.id = t.conteudo_id
left join diztudo.edital_topico_assuntos v on v.topico_id = t.id and v.ativo;

-- Conserva as versões anteriores para recuperação e libera os nomes usados pela API.
alter materialized view diztudo.mv_edital_disciplinas rename to mv_edital_disciplinas_028;
alter materialized view diztudo.mv_edital_assuntos rename to mv_edital_assuntos_028;

create materialized view diztudo.mv_edital_disciplinas as
with disciplinas_conteudo as (
    select distinct conteudo_id, disciplina from diztudo.edital_topicos_resumo
    union
    select c.id, coalesce(c.disciplina, '')
    from diztudo.edital_conteudos c
    where not exists (select from diztudo.edital_topicos t where t.conteudo_id = c.id)
)
select a.banca, d.disciplina, coalesce(b.bloco, '') as bloco,
       count(distinct ec.arquivo_id)::integer as editais,
       count(distinct ec.concurso_id)::integer as concursos,
       count(distinct ec.id)::integer as cargos,
       round(avg(c.questoes) filter (where c.disciplina = d.disciplina), 1) as questoes_media,
       min(e.ano) as de, max(e.ano) as ate
from disciplinas_conteudo d
join diztudo.edital_conteudos c on c.id = d.conteudo_id
join diztudo.edital_blocos b on b.id = c.bloco_id
join diztudo.edital_cargos ec on ec.id = b.cargo_id
join diztudo.acervo_arquivos a on a.id = ec.arquivo_id
left join diztudo.acervo_eventos e on e.id = ec.evento_id
group by a.banca, d.disciplina, coalesce(b.bloco, '');

create unique index mv_edital_disciplinas_039_chave
    on diztudo.mv_edital_disciplinas (banca, disciplina, bloco);

create materialized view diztudo.mv_edital_assuntos as
select a.banca, t.disciplina, t.assunto,
       count(distinct t.topico_id)::integer as topicos,
       count(distinct ec.arquivo_id)::integer as editais,
       count(distinct ec.concurso_id)::integer as concursos,
       count(distinct ec.id)::integer as cargos
from diztudo.edital_topicos_resumo t
join diztudo.edital_conteudos c on c.id = t.conteudo_id
join diztudo.edital_blocos b on b.id = c.bloco_id
join diztudo.edital_cargos ec on ec.id = b.cargo_id
join diztudo.acervo_arquivos a on a.id = ec.arquivo_id
group by a.banca, t.disciplina, t.assunto;

create unique index mv_edital_assuntos_039_chave
    on diztudo.mv_edital_assuntos (banca, disciplina, assunto);

-- Recria a função para que as próximas atualizações usem as views desta migração.
create or replace function diztudo.atualizar_resumos() returns void
language plpgsql security definer set search_path = diztudo, public as $$
begin
    refresh materialized view concurrently diztudo.mv_incidencia_ano;
    refresh materialized view concurrently diztudo.mv_incidencia_orgao;
    refresh materialized view concurrently diztudo.mv_incidencia_cargo;
    refresh materialized view concurrently diztudo.mv_edital_disciplinas;
    refresh materialized view concurrently diztudo.mv_edital_assuntos;
end
$$;

grant select on diztudo.mv_edital_disciplinas, diztudo.mv_edital_assuntos to diztudo_api;
commit;
