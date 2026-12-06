-- Base de questões de uma ou mais bancas (projeto próprio do Neon). Mesmas tabelas que ficavam no banco central, sem
-- chave estrangeira para acervo_arquivos (que continua no central): arquivo_id é o id do caderno lá.
--   acervo_questoes  classificação de cada questão (disciplina, assunto), para a incidência
--   acervo_itens     texto, alternativas e gabarito das questões do piloto, com a família (numeração única do central)
--   acervo_bases     textos-base compartilhados por várias questões
-- Aplicar em cada base com o dono do banco (php bin/migrar.php --bases migrations/bancas/001_questoes.sql).
begin;
create extension if not exists pg_trgm with schema public;
create schema if not exists diztudo;
create table if not exists diztudo.acervo_questoes (
    arquivo_id  bigint not null,
    numero      smallint not null,
    banca       text not null,
    evento      text not null,
    ano         smallint,
    hash        text not null,
    disciplina  text,
    assunto     text,
    primary key (arquivo_id, numero)
);
create index if not exists acervo_questoes_banca_ano on diztudo.acervo_questoes (banca, ano);
create index if not exists acervo_questoes_hash on diztudo.acervo_questoes (banca, evento, hash);
create table if not exists diztudo.acervo_bases (
    id     bigserial primary key,
    hash   text not null unique,
    texto  text not null
);
create table if not exists diztudo.acervo_itens (
    id            bigserial primary key,
    arquivo_id    bigint not null,
    numero        smallint not null,
    banca         text not null,
    evento        text not null,
    ano           smallint,
    hash          text not null,
    disciplina    text not null,
    assunto       text,
    enunciado     text not null,
    alternativas  jsonb not null default '[]',
    contexto      text,
    base_id       bigint references diztudo.acervo_bases(id),
    gabarito      text,
    busca         text not null,
    familia       bigint,
    unique (arquivo_id, numero)
);
create unique index if not exists acervo_itens_unico on diztudo.acervo_itens (banca, evento, hash);
create index if not exists acervo_itens_filtro on diztudo.acervo_itens (banca, disciplina, assunto, ano);
create index if not exists acervo_itens_familia on diztudo.acervo_itens (familia);
create index if not exists acervo_itens_evento on diztudo.acervo_itens (banca, evento);
create index if not exists acervo_itens_busca on diztudo.acervo_itens using gin (busca public.gin_trgm_ops);
grant usage on schema diztudo to diztudo_api;
grant select, insert, update, delete on diztudo.acervo_questoes, diztudo.acervo_itens, diztudo.acervo_bases to diztudo_api;
grant usage, select on sequence diztudo.acervo_itens_id_seq, diztudo.acervo_bases_id_seq to diztudo_api;
commit;
