-- DizTudo – tabelas da API PHP (padrão do SplitApp). Rodar com o papel dono do banco:
--   DIZTUDO_DB_URL='postgresql://neondb_owner:...' php bin/migrar.php migrations/001_schema.sql
-- As tabelas antigas (diztudo.estado e diztudo.autorizados, usadas pela Data API do Neon) não mudam.

begin;

create schema if not exists diztudo;

create table if not exists diztudo.usuarios (
  id            uuid primary key default gen_random_uuid(),
  email         text not null unique check (email = lower(email)),
  nome          text,
  foto          text,
  google_sub    text,
  criado_em     timestamptz not null default now(),
  ultimo_acesso timestamptz
);

create table if not exists diztudo.sessoes (                 -- só o sha256 do token do cookie
  token_hash     text primary key,
  usuario_id     uuid not null references diztudo.usuarios(id) on delete cascade,
  criada_em      timestamptz not null default now(),
  expira_em      timestamptz not null,
  ip             text,
  agente         text,
  token_registro text                                         -- ID token do Google para o registro de acessos (uso único)
);
create index if not exists sessoes_usuario on diztudo.sessoes(usuario_id);
create index if not exists sessoes_expira on diztudo.sessoes(expira_em);

create table if not exists diztudo.oauth_estados (           -- "state" + PKCE do login Google, de uso único
  estado_hash text primary key,
  verificador text not null,
  volta       text not null,
  expira_em   timestamptz not null
);

create table if not exists diztudo.estado_usuario (          -- documento de estudo de cada usuário
  usuario_id    uuid primary key references diztudo.usuarios(id) on delete cascade,
  dados         jsonb not null default '{}'::jsonb check (jsonb_typeof(dados) = 'object'),
  provas        jsonb not null default '[]'::jsonb check (jsonb_typeof(provas) = 'array'),
  versao        integer not null default 0,                   -- 0 = ainda não gravado pela API
  atualizado_em timestamptz not null default now()
);

create table if not exists diztudo.ia_uso (                  -- limite diário de pedidos à IA
  usuario_id     uuid not null references diztudo.usuarios(id) on delete cascade,
  dia            date not null,
  chamadas       integer not null default 0,
  tokens_entrada bigint not null default 0,
  tokens_saida   bigint not null default 0,
  primary key (usuario_id, dia)
);

commit;
