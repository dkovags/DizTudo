-- Cópia de segurança dos PDFs do acervo em outro serviço (Dropbox agora; Google Drive depois). Uma linha por arquivo e
-- destino: o envio retoma de onde parou, não repete o que já foi e desiste de um arquivo depois de 3 falhas.
-- "caminho" é único por destino, para dois arquivos nunca caírem no mesmo lugar.
begin;
create table if not exists diztudo.acervo_backups (
    arquivo_id  bigint not null references diztudo.acervo_arquivos(id) on delete cascade,
    destino     text not null,              -- 'dropbox', 'gdrive'
    caminho     text not null,
    situacao    text not null default 'ok' check (situacao in ('ok', 'falha')),
    bytes       integer,
    tentativas  smallint not null default 1,
    erro        text,
    enviado_em  timestamptz not null default now(),
    primary key (arquivo_id, destino)
);
create unique index if not exists acervo_backups_caminho on diztudo.acervo_backups (destino, lower(caminho));
grant select, insert, update, delete on diztudo.acervo_backups to diztudo_api;
commit;
