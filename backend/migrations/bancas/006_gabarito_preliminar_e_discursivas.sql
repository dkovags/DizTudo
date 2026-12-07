-- Gabarito preliminar ao lado do definitivo, e discursivas no banco de questões (06/12/2026, bases ainda vazias).
--   questoes_texto.gabarito             resposta em uso (definitivo, quando houver)
--   questoes_texto.gabarito_fonte       de onde veio: definitivo, preliminar ou gabarito sem indicação ("gabarito")
--   questoes_texto.gabarito_preliminar  resposta do gabarito preliminar; diferente do definitivo = alterada ou anulada
--                                       depois dos recursos (questão em que a banca errou ou foi ambígua)
--   discursivas   questões discursivas (redação, estudo de caso, peça, questão) com o padrão de resposta da banca
begin;
alter table diztudo.questoes_texto add column if not exists gabarito_preliminar text;
alter table diztudo.questoes_texto add column if not exists gabarito_fonte text;
alter table diztudo.questoes_texto drop constraint if exists questoes_texto_gabarito_preliminar;
alter table diztudo.questoes_texto add constraint questoes_texto_gabarito_preliminar
    check (gabarito_preliminar is null or gabarito_preliminar in ('A', 'B', 'C', 'D', 'E', 'X'));
alter table diztudo.questoes_texto drop constraint if exists questoes_texto_gabarito_fonte;
alter table diztudo.questoes_texto add constraint questoes_texto_gabarito_fonte
    check (gabarito_fonte is null or gabarito_fonte in ('definitivo', 'preliminar', 'gabarito'));

create table if not exists diztudo.discursivas (
    id                 bigserial primary key,
    arquivo_id         bigint not null,               -- arquivo da prova discursiva no central
    banca              text not null,
    concurso_id        integer not null,
    evento_id          integer not null,
    cargo_id           integer,
    ano                smallint,
    data_prova         date,
    numero             smallint not null,
    tipo               text not null check (tipo in ('redacao', 'estudo_caso', 'peca', 'questao')),
    disciplina         text,
    assunto            text,
    enunciado          text not null,
    textos_apoio       text,
    linhas             smallint,                      -- limite de linhas, quando a prova diz
    padrao             text,                          -- padrão de resposta (espelho) da banca
    padrao_arquivo_id  bigint,                        -- arquivo do padrão de resposta no central
    hash               text not null,
    taxonomia_versao   text,
    gravado_em         timestamptz not null default now(),
    unique (arquivo_id, numero)
);
create index if not exists discursivas_concurso_hash on diztudo.discursivas (concurso_id, hash);
create index if not exists discursivas_disciplina on diztudo.discursivas (banca, disciplina, assunto);
create index if not exists discursivas_sem_padrao on diztudo.discursivas (concurso_id) where padrao is null;
grant select, insert, update, delete on diztudo.discursivas to diztudo_api;
grant usage, select on sequence diztudo.discursivas_id_seq to diztudo_api;
commit;
