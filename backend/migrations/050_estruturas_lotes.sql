-- Migração 050 (central): lotes de estruturas de edital no armazenamento de objetos. As estruturas prontas (048) feitas
-- no ambiente do Claude são enviadas num arquivo só (JSON com gzip: {"<arquivo_id>": estrutura, ...}) ao depósito de
-- uma banca, por URL assinada, e registradas aqui com o SHA-256. A manutenção lê o objeto, confere o SHA-256 e grava cada
-- estrutura em edital_estruturas_prontas; daí em diante segue o caminho de sempre (aplicação sem IA).
-- Substitui a gravação em partes (049), que dependia de cópia manual do texto.
create table if not exists diztudo.edital_estruturas_lotes (
    objeto       text primary key,
    banca        text not null,
    deposito     smallint not null default 1,
    sha256       text not null,
    editais      integer,
    fonte        text not null,
    criado_em    timestamptz not null default now(),
    aplicado_em  timestamptz,
    erro         text
);
grant select, insert, update on diztudo.edital_estruturas_lotes to diztudo_api;
