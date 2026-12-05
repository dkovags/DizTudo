-- DizTudo – acervo de provas das bancas (começando pela Cebraspe): catálogo de concursos e arquivos oficiais,
-- com o texto extraído dos cadernos e gabaritos. Os PDFs continuam no site oficial (url); aqui fica o que se usa.

begin;

create table if not exists diztudo.acervo_eventos (
  banca          text not null default 'cebraspe',
  codigo         text not null,                       -- ex.: TST_23 (endereço do concurso no site da banca)
  id_evento      integer,
  nome           text,
  nome_abreviado text,
  ano            integer,
  fase           text,                                -- encerrado, em-andamento...
  cargos         jsonb,
  atualizado_em  timestamptz not null default now(),
  primary key (banca, codigo)
);

create table if not exists diztudo.acervo_arquivos (
  id            bigserial primary key,
  banca         text not null default 'cebraspe',
  evento        text not null,
  nome_arquivo  text not null,
  descricao     text,
  tipo          text not null,                        -- prova_objetiva, gabarito_definitivo, gabarito_preliminar, discursiva, padrao_resposta, outro
  data_arquivo  timestamptz,
  url           text not null,
  status        text not null default 'pendente',     -- pendente, extraido, falhou, ignorado
  texto         text,                                 -- texto extraído (o Postgres compacta)
  paginas       integer,
  bytes         integer,
  sha256        text,
  erro          text,
  tentativas    integer not null default 0,
  extraido_em   timestamptz,
  criado_em     timestamptz not null default now(),
  unique (banca, evento, nome_arquivo),
  foreign key (banca, evento) references diztudo.acervo_eventos (banca, codigo) on delete cascade
);
create index if not exists acervo_arquivos_fila on diztudo.acervo_arquivos (status, tipo) where status = 'pendente';
create index if not exists acervo_arquivos_evento on diztudo.acervo_arquivos (banca, evento);

grant select, insert, update, delete on diztudo.acervo_eventos, diztudo.acervo_arquivos to diztudo_api;
grant usage, select on sequence diztudo.acervo_arquivos_id_seq to diztudo_api;

commit;
