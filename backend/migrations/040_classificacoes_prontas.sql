-- Classificações prontas (PD0021): disciplina e assunto de questões já decididos fora da IA da API, por exemplo pelo
-- Claude numa conversa com o Diego, para o piloto sem custo. A chave é o hash da questão (RegrasQuestoes::hash, os 400
-- primeiros caracteres sem pontuação), o mesmo usado nas bases das bancas. Na classificação, uma questão com
-- classificação pronta não vai para a IA; o caderno fica com modelo_ia = fonte quando nenhuma questão precisou da IA.
begin;

create table if not exists diztudo.classificacoes_prontas (
    hash        text primary key,
    disciplina  text not null references diztudo.disciplinas(codigo),
    assunto     text,
    fonte       text not null,          -- quem classificou, ex.: 'claude:opus-5.5-chat'
    arquivo_id  bigint,                 -- caderno de origem (só para conferência)
    n           smallint,               -- número da questão no caderno de origem
    criado_em   timestamptz not null default now(),
    foreign key (disciplina, assunto) references diztudo.assuntos(disciplina, codigo)
);
create index if not exists classificacoes_prontas_arquivo on diztudo.classificacoes_prontas (arquivo_id);

grant select, insert on diztudo.classificacoes_prontas to diztudo_api;   -- insert: a recarga (045) guarda a classificação com o hash novo

commit;
