-- Armazenamentos extras do acervo (um projeto do Neon Object Storage por banca), lidos pelo cron além dos do config.php.
-- Permite ligar uma banca nova sem editar o config.php no servidor. Com 'disparar', as tarefas agendadas que já existem
-- iniciam em segundo plano a tarefa dessa banca (cada banca tem a própria trava, então nunca roda em dobro).
begin;
create table if not exists diztudo.acervo_armazenamentos (
  banca     text primary key,
  endpoint  text not null,
  regiao    text not null default 'us-east-1',
  bucket    text not null default 'provas',
  chave     text not null,
  segredo   text not null,
  disparar  boolean not null default true,
  criado_em timestamptz not null default now()
);
grant select on diztudo.acervo_armazenamentos to diztudo_api;
commit;
