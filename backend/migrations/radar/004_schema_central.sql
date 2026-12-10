-- Radar DizTudo: instalação central isolada. Não executar no ambiente antigo nem em produção sem homologação.
BEGIN;
CREATE SCHEMA IF NOT EXISTS radar;
GRANT USAGE ON SCHEMA radar TO diztudo_api;
-- Radar independente do acervo e da taxonomia. Aplicar como dono, antes de ativar.
create table if not exists radar.certames (
 id bigint generated always as identity primary key,
 chave text not null unique, orgao text not null, cnpj text, uf text, esfera text,
 titulo text not null, criado_em timestamptz not null default now(),
 atualizado_em timestamptz not null default now()
);
create table if not exists radar.atos (
 id bigint generated always as identity primary key,
 certame_id bigint not null references radar.certames(id),
 fonte text not null, identificador text not null, versao char(64) not null,
 tipo text not null, titulo text not null, publicado_em date, url text not null,
 banca text, processo text, conteudo jsonb not null,
 coletado_em timestamptz not null default now(),
 unique(fonte, identificador, versao)
);
create index if not exists radar_atos_certame on radar.atos(certame_id, publicado_em desc);
create table if not exists radar.documentos (
 id bigint generated always as identity primary key,
 ato_id bigint not null references radar.atos(id),
 url text not null, nome text not null, tipo text,
 estado text not null default 'pendente' check (estado in ('pendente','armazenado','falha','nao_pdf')),
 sha256 char(64), objeto text, bytes bigint, erro text,
 coletado_em timestamptz, unique(ato_id,url),
 check (estado <> 'armazenado' or (sha256 is not null and objeto is not null and bytes > 0))
);
create table if not exists radar.versoes_documentais (
 documento_id bigint not null references radar.documentos(id),
 sha256 char(64) not null, objeto text not null, bytes bigint not null,
 coletado_em timestamptz not null default now(), primary key(documento_id,sha256)
);
create table if not exists radar.cargos (
 id bigint generated always as identity primary key,
 ato_id bigint not null references radar.atos(id),
 documento_id bigint references radar.documentos(id),
 cargo text not null, area text, especialidade text, escolaridade text, localidade text,
 vagas integer check(vagas >= 0), cadastro_reserva integer check(cadastro_reserva >= 0),
 remuneracao numeric(14,2), jornada text, evidencia text not null,
 confiabilidade text not null check(confiabilidade in ('confirmada','prevista','inferida','a_validar')),
 chave char(64) not null unique
);
create index if not exists radar_cargos_ato on radar.cargos(ato_id);
create table if not exists radar.execucoes (
 id bigint generated always as identity primary key,
 fonte text not null, inicio timestamptz not null default now(), fim timestamptz,
 periodo_inicio date, periodo_fim date, estado text not null default 'executando',
 atos integer not null default 0, erro text
);
grant select,insert,update on radar.certames,radar.atos,radar.documentos,radar.versoes_documentais,radar.cargos,radar.execucoes to diztudo_api;
grant usage,select on sequence radar.certames_id_seq,radar.atos_id_seq,radar.documentos_id_seq,radar.cargos_id_seq,radar.execucoes_id_seq to diztudo_api;

-- Visão conservadora: indício não equivale a confirmação de que ainda não existe edital.
create or replace view radar.situacao as
select c.id as certame_id,
 case when t.tipo is not null then t.tipo
      when e.data_evidencia >= current_date-180 then 'indicio_pre_edital'
      else 'situacao_a_verificar' end as situacao,
 e.tipo as ultima_evidencia,
 e.data_evidencia as data_evidencia
from radar.certames c
left join lateral (
 select a.tipo
 from radar.atos a
 where a.certame_id=c.id and a.tipo in ('edital_publicado','cancelado','revogado','suspenso')
 order by a.publicado_em desc nulls last,a.id desc limit 1
) t on true
left join lateral (
 select a.tipo, coalesce(a.publicado_em,
 case when (a.conteudo->>'data_ato') ~ '^[0-9]{4}-[0-9]{2}-[0-9]{2}$' then (a.conteudo->>'data_ato')::date end) data_evidencia
 from radar.atos a where a.certame_id=c.id
 order by data_evidencia desc nulls last,a.id desc limit 1
) e on true;
grant select on radar.situacao to diztudo_api;

-- Histórico da coleta remota: distinto do armazenamento definitivo de documentos.
create table if not exists radar.lotes_remotos (
 id bigint generated always as identity primary key,
 fonte text not null, execucao text not null unique, artefato_url text not null,
 coletado_em timestamptz not null, expira_em timestamptz,
 manifesto jsonb not null check(jsonb_typeof(manifesto)='array')
);
create table if not exists radar.itens_remotos (
 lote_id bigint not null references radar.lotes_remotos(id),
 documento_id bigint not null references radar.documentos(id),
 estado text not null check(estado in ('baixado_temporario','falha')),
 sha256 char(64), bytes bigint, arquivo text, erro text,
 primary key(lote_id,documento_id),
 check(estado<>'baixado_temporario' or (sha256 is not null and bytes>0 and arquivo is not null))
);
grant select,insert,update on radar.lotes_remotos,radar.itens_remotos to diztudo_api;
grant usage,select on sequence radar.lotes_remotos_id_seq to diztudo_api;

CREATE TABLE IF NOT EXISTS radar.staging_originais (
 sha256 char(64) PRIMARY KEY, original bytea NOT NULL CHECK(octet_length(original) BETWEEN 1 AND 1048576),
 manifesto jsonb NOT NULL, linhas jsonb, coletado_em timestamptz NOT NULL DEFAULT now(),
 CHECK(sha256=encode(pg_catalog.sha256(original),'hex'))
);
GRANT SELECT,INSERT,UPDATE ON radar.staging_originais TO diztudo_api;
COMMIT;
