-- Migração 047 (central): cópia dos logs do servidor no banco, para consulta sem acesso ao cPanel (pedido do Diego em
-- 08/12/2026). A cada execução do 'trabalhar' (cron), o processo principal grava o fim de cada acervo_*.log (até 200
-- linhas e 40 KB, com cadeias de conexão, chaves e tokens mascarados), o estado das travas e das marcas e, se o
-- servidor permitir, a lista de processos do DizTudo. Uma linha por arquivo; é sobrescrita a cada execução.
create table if not exists diztudo.servidor_logs (
    nome           text primary key,
    conteudo       text not null,
    bytes          bigint,
    modificado_em  timestamptz,
    atualizado_em  timestamptz not null default now()
);
grant select, insert, update, delete on diztudo.servidor_logs to diztudo_api;
