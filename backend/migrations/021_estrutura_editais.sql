-- Estrutura dos editais extraída em massa no servidor (com a IA), ligada ao concurso e ao cargo, e tópicos do
-- conteúdo programático ligados aos assuntos. Só acrescenta: pode ser aplicada antes da implantação.
--   edital_cargos.evento_id   concurso do edital (acervo_eventos.id)
--   edital_cargos.cargo_id    cargo do concurso (cargos.id, migração 017; origem 'edital'). Atenção: edital_blocos.cargo_id
--                             continua apontando para edital_cargos.id
--   edital_topicos            um tópico por linha, com a disciplina do conteúdo e o assunto reconhecido (ou null)
--   edital_extracoes          fila e histórico da extração em massa: um registro por edital tentado
begin;
alter table diztudo.edital_cargos add column if not exists evento_id integer references diztudo.acervo_eventos(id),
    add column if not exists cargo_id integer references diztudo.cargos(id) on delete set null;
create index if not exists edital_cargos_evento on diztudo.edital_cargos (evento_id);
create table if not exists diztudo.edital_topicos (
    id           bigserial primary key,
    conteudo_id  bigint not null references diztudo.edital_conteudos(id) on delete cascade,
    ordem        smallint not null,
    texto        text not null,
    disciplina   text,
    assunto      text,
    foreign key (disciplina, assunto) references diztudo.assuntos(disciplina, codigo),
    unique (conteudo_id, ordem)
);
create index if not exists edital_topicos_assunto on diztudo.edital_topicos (disciplina, assunto);
create table if not exists diztudo.edital_extracoes (
    arquivo_id  bigint primary key references diztudo.acervo_arquivos(id) on delete cascade,
    situacao    text not null check (situacao in ('ok', 'sem_estrutura', 'falhou')),
    tentativas  smallint not null default 1,
    cargos      smallint,
    data_prova  date,
    erro        text,
    em          timestamptz not null default now()
);
create index if not exists edital_extracoes_em on diztudo.edital_extracoes (em);
grant select, insert, update, delete on diztudo.edital_topicos, diztudo.edital_extracoes to diztudo_api;
grant usage, select on sequence diztudo.edital_topicos_id_seq to diztudo_api;
commit;
