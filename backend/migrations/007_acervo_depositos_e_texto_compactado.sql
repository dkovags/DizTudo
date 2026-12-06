-- 1) Mais de um repositório (depósito) por banca: o 1º é o do config.php (ou a linha ordem = 1 desta tabela) e os demais
--    entram em sequência quando o anterior chega ao limite. Cada arquivo guarda em qual depósito está.
-- 2) Texto extraído compactado (gzip, em bytea): cerca de metade do espaço da compressão automática do Postgres.
begin;
alter table diztudo.acervo_armazenamentos add column if not exists ordem smallint not null default 1;
alter table diztudo.acervo_armazenamentos drop constraint if exists acervo_armazenamentos_pkey;
alter table diztudo.acervo_armazenamentos add primary key (banca, ordem);
alter table diztudo.acervo_arquivos add column if not exists deposito smallint not null default 1;
alter table diztudo.acervo_arquivos add column if not exists texto_gz bytea;
commit;
