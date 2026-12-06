-- Questões distribuídas por banca, cada base num projeto do Neon (1 GB cada no plano gratuito). O banco central guarda:
--   questoes_bases     registro das bases (quais bancas, papel, janela de anos, situação, tamanho medido); a string de
--                      conexão de cada base fica no config.php ('questoes_bases' => [id => url]), nunca no banco;
--   acervo_incidencia  resumo do que cada banca cobra (questões por concurso, disciplina e assunto), para o gráfico e os
--                      pesos do caderno sem acordar as bases;
--   acervo_familia_seq numeração única das famílias de questões parecidas, válida em todas as bases (a Cebraspe tem duas).
-- acervo_arquivos.questoes_base diz em que base estão as questões de cada caderno.
-- As tabelas de questões nas bases vêm de migrations/bancas/. As antigas acervo_questoes, acervo_itens e acervo_bases do
-- central ficam sem uso.
begin;
create table if not exists diztudo.questoes_bases (
    id           text primary key,
    bancas       text[] not null,
    papel        text not null check (papel in ('principal', 'auxiliar', 'unica')),
    janela_anos  smallint,              -- principal: guarda as provas dos últimos N anos (janela móvel)
    ano_inicio   smallint,              -- auxiliar: intervalo de anos que recebe (nulo = sem limite)
    ano_fim      smallint,
    situacao     text not null default 'ativa' check (situacao in ('ativa', 'somente_leitura', 'cheia')),
    projeto      text,                  -- projeto do Neon (só para referência)
    descricao    text,
    tamanho_mb   integer,
    medido_em    timestamptz
);
insert into diztudo.questoes_bases (id, bancas, papel, janela_anos, projeto, descricao) values
    ('cebraspe', '{cebraspe}', 'principal', 10, 'crimson-mud-97915994', 'Cebraspe, provas dos últimos 10 anos'),
    ('cebraspe_antigas', '{cebraspe}', 'auxiliar', null, 'small-sun-21191105', 'Cebraspe, provas com mais de 10 anos'),
    ('fcc', '{fcc}', 'unica', null, 'crimson-fog-89427472', 'FCC'),
    ('fgv', '{fgv}', 'unica', null, 'steep-king-99318951', 'FGV'),
    ('grupo_a', '{vunesp,cesgranrio,ibfc,quadrix,consulplan}', 'unica', null, 'weathered-silence-06572564', 'Vunesp, Cesgranrio, IBFC, Quadrix e Consulplan'),
    ('grupo_b', '{funrio}', 'unica', null, 'bitter-leaf-49520552', 'Funrio e as bancas novas (IADES, AOCP...)')
on conflict (id) do nothing;
create table if not exists diztudo.acervo_incidencia (
    banca       text not null,
    evento      text not null,
    ano         smallint,
    disciplina  text not null,
    assunto     text not null default '',   -- '' = sem assunto
    questoes    integer not null,
    primary key (banca, evento, disciplina, assunto)
);
create index if not exists acervo_incidencia_banca_ano on diztudo.acervo_incidencia (banca, ano);
create sequence if not exists diztudo.acervo_familia_seq;
alter table diztudo.acervo_arquivos add column if not exists questoes_base text;
grant select, update on diztudo.questoes_bases to diztudo_api;
grant select, insert, update, delete on diztudo.acervo_incidencia to diztudo_api;
grant usage, select on sequence diztudo.acervo_familia_seq to diztudo_api;
commit;
