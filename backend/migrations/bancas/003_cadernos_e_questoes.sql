-- Estrutura enxuta das bases de questões (substitui 001 e 002, quando as bases ainda estavam vazias):
--   cadernos         um por caderno: banca, concurso (evento_id, número do central), ano, cargo
--   questoes         uma por questão: caderno, número, hash, disciplina, assunto, bloco (classificação num lugar só);
--                    evento_id repetido aqui (4 bytes) para achar a mesma questão no concurso sem juntar tabelas
--   questoes_texto   1:1 com questoes, só nas disciplinas do piloto: enunciado, alternativas, texto-base, gabarito,
--                    texto normalizado para a semelhança e família (numeração do central)
--   textos_base      textos compartilhados por várias questões, únicos por hash
-- Banca, código do concurso e ano não se repetem mais em cada questão.
begin;
drop table if exists diztudo.acervo_itens;
drop table if exists diztudo.acervo_bases;
drop table if exists diztudo.acervo_questoes;
create table if not exists diztudo.cadernos (
    arquivo_id  bigint primary key,
    banca       text not null,
    evento_id   integer not null,
    ano         smallint,
    cargo_id    integer,
    gravado_em  timestamptz not null default now()
);
create index if not exists cadernos_banca_ano on diztudo.cadernos (banca, ano);
create index if not exists cadernos_evento on diztudo.cadernos (evento_id);
create table if not exists diztudo.questoes (
    id          bigserial primary key,
    arquivo_id  bigint not null references diztudo.cadernos(arquivo_id) on delete cascade,
    evento_id   integer not null,
    numero      smallint not null,
    hash        text not null,
    disciplina  text,
    assunto     text,
    bloco       text,
    unique (arquivo_id, numero)
);
create index if not exists questoes_evento_hash on diztudo.questoes (evento_id, hash);
create index if not exists questoes_disciplina on diztudo.questoes (disciplina, assunto);
create table if not exists diztudo.textos_base (
    id     bigserial primary key,
    hash   text not null unique,
    texto  text not null
);
create table if not exists diztudo.questoes_texto (
    questao_id    bigint primary key references diztudo.questoes(id) on delete cascade,
    enunciado     text not null,
    alternativas  jsonb not null default '[]',
    contexto      text,
    base_id       bigint references diztudo.textos_base(id),
    gabarito      text,
    busca         text not null,
    familia       bigint
);
create index if not exists questoes_texto_familia on diztudo.questoes_texto (familia);
create index if not exists questoes_texto_busca on diztudo.questoes_texto using gin (busca public.gin_trgm_ops);
grant usage on schema diztudo to diztudo_api;
grant select, insert, update, delete on diztudo.cadernos, diztudo.questoes, diztudo.questoes_texto, diztudo.textos_base to diztudo_api;
grant usage, select on sequence diztudo.questoes_id_seq, diztudo.textos_base_id_seq to diztudo_api;
commit;
