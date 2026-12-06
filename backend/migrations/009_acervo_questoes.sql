-- Questões dos cadernos de prova, separadas e classificadas por disciplina e assunto, para medir o que cada banca
-- mais cobra (por período). Não guarda o texto da questão (fica no caderno): só o número, um resumo (hash) do texto,
-- para não contar duas vezes a mesma questão repetida em cadernos de cargos diferentes do mesmo concurso, e a classificação.
begin;
create table if not exists diztudo.acervo_questoes (
    arquivo_id  bigint not null references diztudo.acervo_arquivos(id) on delete cascade,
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
-- situação da separação/classificação de cada caderno: null (ainda não), 'classificado', 'sem_questoes', 'falhou'
alter table diztudo.acervo_arquivos add column if not exists questoes_status text;
alter table diztudo.acervo_arquivos add column if not exists questoes smallint;
alter table diztudo.acervo_arquivos add column if not exists questoes_tentativas smallint not null default 0;
-- uso diário da IA pelo trabalho de classificação (o limite gratuito é dividido com os usuários)
create table if not exists diztudo.acervo_uso_ia (dia date primary key, pedidos int not null default 0);
grant select, insert, update, delete on diztudo.acervo_questoes, diztudo.acervo_uso_ia to diztudo_api;
commit;
