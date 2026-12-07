-- Histórico dos backups além dos PDFs (banco, fontes, config.php, snapshot do Neon): uma linha por execução, com o
-- resultado ou o erro, para conferir sem acesso aos logs do servidor e para o relatório avisar se faltar uma cópia.
begin;
create table if not exists diztudo.backup_execucoes (
    id        bigserial primary key,
    tarefa    text not null,
    situacao  text not null check (situacao in ('ok', 'parcial', 'falhou')),
    detalhe   jsonb,
    em        timestamptz not null default now()
);
create index if not exists backup_execucoes_em on diztudo.backup_execucoes (em desc);
grant select, insert, delete on diztudo.backup_execucoes to diztudo_api;
grant usage, select on sequence diztudo.backup_execucoes_id_seq to diztudo_api;
commit;
