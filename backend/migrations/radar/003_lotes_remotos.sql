-- Histórico da coleta remota: distinto do armazenamento definitivo de documentos.
create table if not exists diztudo.radar_lotes_remotos (
 id bigint generated always as identity primary key,
 fonte text not null, execucao text not null unique, artefato_url text not null,
 coletado_em timestamptz not null, expira_em timestamptz,
 manifesto jsonb not null check(jsonb_typeof(manifesto)='array')
);
create table if not exists diztudo.radar_itens_remotos (
 lote_id bigint not null references diztudo.radar_lotes_remotos(id),
 documento_id bigint not null references diztudo.radar_documentos(id),
 estado text not null check(estado in ('baixado_temporario','falha')),
 sha256 char(64), bytes bigint, arquivo text, erro text,
 primary key(lote_id,documento_id),
 check(estado<>'baixado_temporario' or (sha256 is not null and bytes>0 and arquivo is not null))
);
grant select,insert,update on diztudo.radar_lotes_remotos,diztudo.radar_itens_remotos to diztudo_api;
grant usage,select on sequence diztudo.radar_lotes_remotos_id_seq to diztudo_api;
