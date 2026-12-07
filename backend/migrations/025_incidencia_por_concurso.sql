-- Incidência, edital e data da prova pelo CONCURSO agrupado (migração 017), não pelo evento: no agregador cada cargo é um
-- evento, e um concurso com 10 cargos contava 10 vezes. Aplicada com as bases ainda vazias (acervo_incidencia vazia).
--   acervo_incidencia   refeita com concurso_id no lugar de evento_id
--   mv_incidencia_ano   conta concursos distintos
--   concursos.data_prova    data de aplicação da prova, vinda da extração dos editais (edital_extracoes.data_prova)
--   edital_cargos.concurso_id   edital, cargos e provas do mesmo concurso juntos
begin;
drop materialized view if exists diztudo.mv_incidencia_ano;
drop table if exists diztudo.acervo_incidencia;
create table diztudo.acervo_incidencia (
    banca        text not null,
    concurso_id  integer not null,
    ano          smallint,
    disciplina   text not null,
    assunto      text not null default '',
    bloco        text not null default '',
    questoes     integer not null,
    primary key (banca, concurso_id, disciplina, assunto, bloco)
);
create index acervo_incidencia_banca_ano on diztudo.acervo_incidencia (banca, ano);
create materialized view diztudo.mv_incidencia_ano as
    select banca, ano, disciplina, assunto, bloco, sum(questoes)::integer as questoes, count(distinct concurso_id)::integer as concursos
      from diztudo.acervo_incidencia group by banca, ano, disciplina, assunto, bloco;
create unique index mv_incidencia_ano_chave on diztudo.mv_incidencia_ano (banca, ano, disciplina, assunto, bloco);
grant select, insert, update, delete on diztudo.acervo_incidencia to diztudo_api;
grant select on diztudo.mv_incidencia_ano to diztudo_api;

alter table diztudo.concursos add column if not exists data_prova date;
update diztudo.concursos c set data_prova = x.data_prova
  from (select e.concurso_id, min(x.data_prova) as data_prova
          from diztudo.edital_extracoes x
          join diztudo.acervo_arquivos a on a.id = x.arquivo_id
          join diztudo.acervo_eventos e on e.banca = a.banca and e.codigo = a.evento
         where x.data_prova is not null and e.concurso_id is not null group by e.concurso_id) x
 where x.concurso_id = c.id and c.data_prova is null;

alter table diztudo.edital_cargos add column if not exists concurso_id integer references diztudo.concursos(id);
update diztudo.edital_cargos ec set concurso_id = e.concurso_id from diztudo.acervo_eventos e
 where e.id = ec.evento_id and ec.concurso_id is null and e.concurso_id is not null;
create index if not exists edital_cargos_concurso on diztudo.edital_cargos (concurso_id);
commit;
