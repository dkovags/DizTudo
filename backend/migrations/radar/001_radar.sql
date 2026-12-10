-- Radar independente do acervo e da taxonomia. Aplicar como dono, antes de ativar.
create table if not exists diztudo.radar_certames (
 id bigint generated always as identity primary key,
 chave text not null unique, orgao text not null, cnpj text, uf text, esfera text,
 titulo text not null, criado_em timestamptz not null default now(),
 atualizado_em timestamptz not null default now()
);
create table if not exists diztudo.radar_atos (
 id bigint generated always as identity primary key,
 certame_id bigint not null references diztudo.radar_certames(id),
 fonte text not null, identificador text not null, versao char(64) not null,
 tipo text not null, titulo text not null, publicado_em date, url text not null,
 banca text, processo text, conteudo jsonb not null,
 coletado_em timestamptz not null default now(),
 unique(fonte, identificador, versao)
);
create index if not exists radar_atos_certame on diztudo.radar_atos(certame_id, publicado_em desc);
create table if not exists diztudo.radar_documentos (
 id bigint generated always as identity primary key,
 ato_id bigint not null references diztudo.radar_atos(id),
 url text not null, nome text not null, tipo text,
 estado text not null default 'pendente' check (estado in ('pendente','armazenado','falha','nao_pdf')),
 sha256 char(64), objeto text, bytes bigint, erro text,
 coletado_em timestamptz, unique(ato_id,url),
 check (estado <> 'armazenado' or (sha256 is not null and objeto is not null and bytes > 0))
);
create table if not exists diztudo.radar_versoes_documentais (
 documento_id bigint not null references diztudo.radar_documentos(id),
 sha256 char(64) not null, objeto text not null, bytes bigint not null,
 coletado_em timestamptz not null default now(), primary key(documento_id,sha256)
);
create table if not exists diztudo.radar_cargos (
 id bigint generated always as identity primary key,
 ato_id bigint not null references diztudo.radar_atos(id),
 documento_id bigint references diztudo.radar_documentos(id),
 cargo text not null, area text, especialidade text, escolaridade text, localidade text,
 vagas integer check(vagas >= 0), cadastro_reserva integer check(cadastro_reserva >= 0),
 remuneracao numeric(14,2), jornada text, evidencia text not null,
 confiabilidade text not null check(confiabilidade in ('confirmada','prevista','inferida','a_validar')),
 chave char(64) not null unique
);
create index if not exists radar_cargos_ato on diztudo.radar_cargos(ato_id);
create table if not exists diztudo.radar_execucoes (
 id bigint generated always as identity primary key,
 fonte text not null, inicio timestamptz not null default now(), fim timestamptz,
 periodo_inicio date, periodo_fim date, estado text not null default 'executando',
 atos integer not null default 0, erro text
);
grant select,insert,update on diztudo.radar_certames,diztudo.radar_atos,diztudo.radar_documentos,diztudo.radar_versoes_documentais,diztudo.radar_cargos,diztudo.radar_execucoes to diztudo_api;
grant usage,select on sequence diztudo.radar_certames_id_seq,diztudo.radar_atos_id_seq,diztudo.radar_documentos_id_seq,diztudo.radar_cargos_id_seq,diztudo.radar_execucoes_id_seq to diztudo_api;
