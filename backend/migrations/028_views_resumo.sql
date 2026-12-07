-- Views de resumo que faltavam (06/12/2026, pedidas pelo Diego). Só acrescenta: pode ser aplicada antes da implantação.
--   acervo_incidencia_cargo  resumo por concurso e CARGO (o cargo do caderno, pela chave do nome), gravado na classificação
--   mv_incidencia_orgao      incidência por órgão (do concurso agrupado): questões e concursos distintos
--   mv_incidencia_cargo      incidência por cargo (chave do nome, juntando concursos), com o nome mais comum
--   mv_edital_disciplinas    o que os editais pedem: por banca, disciplina e bloco (editais, concursos, cargos, questões)
--   mv_edital_assuntos       os tópicos dos editais por disciplina e assunto reconhecido (assunto '' = não reconhecido)
--   atualizar_resumos()      passa a atualizar todas as views (cada uma tem índice único, para o refresh concorrente)
-- Chaves sem nulos (coalesce) porque o refresh concorrente compara as linhas pelo índice único.
begin;
create table if not exists diztudo.acervo_incidencia_cargo (
    banca        text not null,
    concurso_id  integer not null,
    cargo_chave  text not null,
    cargo_nome   text not null,
    ano          smallint,
    disciplina   text not null,
    assunto      text not null default '',
    bloco        text not null default '',
    questoes     integer not null,
    primary key (banca, concurso_id, cargo_chave, disciplina, assunto, bloco)
);
create index if not exists acervo_incidencia_cargo_chave on diztudo.acervo_incidencia_cargo (cargo_chave);

drop materialized view if exists diztudo.mv_incidencia_orgao;
create materialized view diztudo.mv_incidencia_orgao as
    select coalesce(k.orgao_id, 0) as orgao_id, i.banca, i.disciplina, i.assunto, i.bloco,
           sum(i.questoes)::integer as questoes, count(distinct i.concurso_id)::integer as concursos,
           min(i.ano) as de, max(i.ano) as ate
      from diztudo.acervo_incidencia i join diztudo.concursos k on k.id = i.concurso_id
     group by coalesce(k.orgao_id, 0), i.banca, i.disciplina, i.assunto, i.bloco;
create unique index mv_incidencia_orgao_chave on diztudo.mv_incidencia_orgao (orgao_id, banca, disciplina, assunto, bloco);

drop materialized view if exists diztudo.mv_incidencia_cargo;
create materialized view diztudo.mv_incidencia_cargo as
    select cargo_chave, banca, disciplina, assunto, bloco,
           mode() within group (order by cargo_nome) as cargo_nome,
           sum(questoes)::integer as questoes, count(distinct concurso_id)::integer as concursos,
           min(ano) as de, max(ano) as ate
      from diztudo.acervo_incidencia_cargo
     group by cargo_chave, banca, disciplina, assunto, bloco;
create unique index mv_incidencia_cargo_chave on diztudo.mv_incidencia_cargo (cargo_chave, banca, disciplina, assunto, bloco);

drop materialized view if exists diztudo.mv_edital_disciplinas;
create materialized view diztudo.mv_edital_disciplinas as
    select a.banca, coalesce(c.disciplina, '') as disciplina, coalesce(b.bloco, '') as bloco,
           count(distinct ec.arquivo_id)::integer as editais, count(distinct ec.concurso_id)::integer as concursos,
           count(distinct ec.id)::integer as cargos, round(avg(c.questoes), 1) as questoes_media,
           min(e.ano) as de, max(e.ano) as ate
      from diztudo.edital_cargos ec
      join diztudo.edital_blocos b on b.cargo_id = ec.id
      join diztudo.edital_conteudos c on c.bloco_id = b.id
      join diztudo.acervo_arquivos a on a.id = ec.arquivo_id
      left join diztudo.acervo_eventos e on e.banca = a.banca and e.codigo = a.evento
     group by a.banca, coalesce(c.disciplina, ''), coalesce(b.bloco, '');
create unique index mv_edital_disciplinas_chave on diztudo.mv_edital_disciplinas (banca, disciplina, bloco);

drop materialized view if exists diztudo.mv_edital_assuntos;
create materialized view diztudo.mv_edital_assuntos as
    select a.banca, coalesce(c.disciplina, '') as disciplina, coalesce(t.assunto, '') as assunto,
           count(*)::integer as topicos, count(distinct ec.arquivo_id)::integer as editais,
           count(distinct ec.concurso_id)::integer as concursos, count(distinct ec.id)::integer as cargos
      from diztudo.edital_topicos t
      join diztudo.edital_conteudos c on c.id = t.conteudo_id
      join diztudo.edital_blocos b on b.id = c.bloco_id
      join diztudo.edital_cargos ec on ec.id = b.cargo_id
      join diztudo.acervo_arquivos a on a.id = ec.arquivo_id
     group by a.banca, coalesce(c.disciplina, ''), coalesce(t.assunto, '');
create unique index mv_edital_assuntos_chave on diztudo.mv_edital_assuntos (banca, disciplina, assunto);

create or replace function diztudo.atualizar_resumos() returns void language plpgsql security definer set search_path = diztudo, public as $$
begin
    refresh materialized view concurrently diztudo.mv_incidencia_ano;
    refresh materialized view concurrently diztudo.mv_incidencia_orgao;
    refresh materialized view concurrently diztudo.mv_incidencia_cargo;
    refresh materialized view concurrently diztudo.mv_edital_disciplinas;
    refresh materialized view concurrently diztudo.mv_edital_assuntos;
end
$$;
revoke all on function diztudo.atualizar_resumos() from public;
grant execute on function diztudo.atualizar_resumos() to diztudo_api;
grant select, insert, update, delete on diztudo.acervo_incidencia_cargo to diztudo_api;
grant select on diztudo.mv_incidencia_orgao, diztudo.mv_incidencia_cargo, diztudo.mv_edital_disciplinas, diztudo.mv_edital_assuntos to diztudo_api;
commit;
