-- Questões reais com texto e gabarito, para montar cadernos com o que a banca mais cobra (piloto: Língua Portuguesa,
-- Direito Constitucional e Direito Administrativo, Cebraspe e FGV). Cada questão entra uma vez por concurso (a mesma
-- questão em cadernos de cargos diferentes não se repete). "familia" agrupa questões parecidas de concursos diferentes
-- da mesma banca (semelhança de trigramas): o tamanho da família mostra quantas vezes a banca cobrou algo muito parecido.
begin;
create extension if not exists pg_trgm;
create table if not exists diztudo.acervo_bases (
    id     bigserial primary key,
    hash   text not null unique,
    texto  text not null
);
create table if not exists diztudo.acervo_itens (
    id            bigserial primary key,
    arquivo_id    bigint not null references diztudo.acervo_arquivos(id) on delete cascade,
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
    gabarito      text,            -- A a E, C ou E (Certo/Errado), X (anulada), null enquanto o gabarito não foi lido
    busca         text not null,   -- texto normalizado para a semelhança
    familia       bigint,
    unique (arquivo_id, numero)
);
create unique index if not exists acervo_itens_unico on diztudo.acervo_itens (banca, evento, hash);
create index if not exists acervo_itens_filtro on diztudo.acervo_itens (banca, disciplina, assunto, ano);
create index if not exists acervo_itens_familia on diztudo.acervo_itens (familia);
create index if not exists acervo_itens_busca on diztudo.acervo_itens using gin (busca gin_trgm_ops);
alter table diztudo.acervo_arquivos add column if not exists gabarito_tentado_em timestamptz;
grant select, insert, update, delete on diztudo.acervo_itens, diztudo.acervo_bases to diztudo_api;
grant usage, select on sequence diztudo.acervo_itens_id_seq, diztudo.acervo_bases_id_seq to diztudo_api;
commit;
