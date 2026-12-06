-- Concursos dos sites oficiais já lidos e deixados de fora (anteriores ao ano em que o site oficial passa a valer, ou
-- números sem concurso), para não serem relidos a cada rodada. Revistos depois de 30 dias.
begin;
create table if not exists diztudo.acervo_oficial_vistos (
    banca     text not null,
    id_site   text not null,
    motivo    text not null,
    visto_em  timestamptz not null default now(),
    primary key (banca, id_site)
);
grant select, insert, update, delete on diztudo.acervo_oficial_vistos to diztudo_api;
commit;
