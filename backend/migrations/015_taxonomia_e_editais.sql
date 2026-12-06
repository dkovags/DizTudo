-- Taxonomia e estrutura dos editais, no banco central.
--   disciplinas, assuntos  taxonomia usada na classificação das questões (antes, constantes no código; o código usa as
--                          constantes como reserva). "apelidos" (sem acento, minúsculas) ajudam a reconhecer o nome que
--                          o edital dá à disciplina. Assunto pode ter um assunto pai (subtópicos).
--   edital_cargos          um cargo de um edital do acervo (acervo_arquivos), com a estrutura gravada na primeira
--                          extração feita por um usuário: os próximos reaproveitam, sem gastar IA
--   edital_blocos          blocos do cargo: conhecimentos básicos, específicos, especializados, complementares
--   edital_conteudos       disciplinas de cada bloco, com o nome do edital, a disciplina reconhecida, o número de
--                          questões e os tópicos do conteúdo programático
-- Resumo de incidência por bloco: acervo_incidencia.bloco ('' = não identificado). Nas bases das bancas, a coluna bloco
-- vem de migrations/bancas/002_bloco.sql.
begin;
create table if not exists diztudo.disciplinas (
    codigo    text primary key,
    nome      text not null,
    area      text,
    apelidos  text[] not null default '{}',
    ordem     smallint,
    ativa     boolean not null default true
);
create table if not exists diztudo.assuntos (
    disciplina  text not null references diztudo.disciplinas(codigo),
    codigo      text not null,
    nome        text not null,
    pai         text,
    ordem       smallint,
    ativo       boolean not null default true,
    primary key (disciplina, codigo)
);
insert into diztudo.disciplinas (codigo, nome, area, apelidos, ordem) values
    ('por', 'Língua Portuguesa', 'linguagens', '{"portugues","lingua portuguesa","redacao oficial","interpretacao de textos"}', 1),
    ('ing', 'Língua Inglesa', 'linguagens', '{"ingles"}', 2),
    ('esp', 'Língua Espanhola', 'linguagens', '{"espanhol"}', 3),
    ('rlm', 'Raciocínio Lógico e Matemática', 'exatas', '{"raciocinio logico","matematica","raciocinio logico matematico","logica"}', 4),
    ('inf', 'Informática e Tecnologia da Informação', 'tecnologia', '{"informatica","nocoes de informatica","tecnologia da informacao","ti","computacao"}', 5),
    ('est', 'Estatística', 'exatas', '{"estatistica"}', 6),
    ('con', 'Direito Constitucional', 'direito', '{"constitucional"}', 7),
    ('adm', 'Direito Administrativo', 'direito', '{"direito administrativo"}', 8),
    ('civ', 'Direito Civil', 'direito', '{"direito civil"}', 9),
    ('pcv', 'Direito Processual Civil', 'direito', '{"processo civil","processual civil"}', 10),
    ('pen', 'Direito Penal', 'direito', '{"direito penal"}', 11),
    ('ppe', 'Direito Processual Penal', 'direito', '{"processo penal","processual penal"}', 12),
    ('tra', 'Direito do Trabalho', 'direito', '{"direito do trabalho","trabalhista"}', 13),
    ('ptr', 'Direito Processual do Trabalho', 'direito', '{"processo do trabalho","processual do trabalho"}', 14),
    ('tri', 'Direito Tributário', 'direito', '{"tributario"}', 15),
    ('fin', 'Direito Financeiro, Orçamento e AFO', 'direito', '{"financeiro","orcamento","afo","administracao financeira e orcamentaria"}', 16),
    ('pre', 'Direito Previdenciário', 'direito', '{"previdenciario","seguridade social"}', 17),
    ('amb', 'Direito Ambiental', 'direito', '{"ambiental"}', 18),
    ('emp', 'Direito Empresarial', 'direito', '{"empresarial","comercial"}', 19),
    ('hum', 'Direitos Humanos', 'direito', '{"direitos humanos"}', 20),
    ('leg', 'Legislação específica do órgão', 'direito', '{"legislacao","regimento interno","lei organica","estatuto"}', 21),
    ('gpu', 'Administração Pública e Gestão', 'gestao', '{"administracao publica","gestao publica","gestao de pessoas","planejamento"}', 22),
    ('agr', 'Administração Geral', 'gestao', '{"administracao geral","administracao"}', 23),
    ('ctb', 'Contabilidade', 'gestao', '{"contabilidade"}', 24),
    ('aud', 'Auditoria e Controle', 'gestao', '{"auditoria","controle externo","controle interno"}', 25),
    ('eco', 'Economia', 'gestao', '{"economia"}', 26),
    ('arq', 'Arquivologia', 'gestao', '{"arquivologia"}', 27),
    ('eti', 'Ética, Integridade e Atualidades', 'gerais', '{"etica","atualidades","integridade","conhecimentos gerais"}', 28),
    ('sau', 'Saúde', 'saude', '{"saude"}', 29),
    ('edu', 'Educação e Pedagogia', 'educacao', '{"educacao","pedagogia"}', 30),
    ('eng', 'Engenharia e Arquitetura', 'engenharia', '{"engenharia","arquitetura"}', 31),
    ('seg', 'Segurança Pública', 'seguranca', '{"seguranca publica"}', 32),
    ('out', 'Outros conhecimentos específicos', 'outros', '{}', 33)
on conflict (codigo) do nothing;
insert into diztudo.assuntos (disciplina, codigo, nome, ordem) values
    ('por', 'p01', 'Compreensão e interpretação de textos', 1),
    ('por', 'p02', 'Tipologia e gêneros textuais', 2),
    ('por', 'p03', 'Coesão e coerência', 3),
    ('por', 'p04', 'Ortografia e acentuação', 4),
    ('por', 'p05', 'Classes de palavras e morfologia', 5),
    ('por', 'p06', 'Sintaxe da oração e do período', 6),
    ('por', 'p07', 'Concordância verbal e nominal', 7),
    ('por', 'p08', 'Regência', 8),
    ('por', 'p09', 'Crase', 9),
    ('por', 'p10', 'Colocação pronominal', 10),
    ('por', 'p11', 'Pontuação', 11),
    ('por', 'p12', 'Reescrita e reorganização de frases', 12),
    ('por', 'p13', 'Semântica e sentido das palavras', 13),
    ('por', 'p14', 'Conectivos e relações de sentido', 14),
    ('por', 'p15', 'Redação oficial', 15),
    ('con', 'c01', 'Teoria da Constituição e princípios fundamentais', 1),
    ('con', 'c02', 'Direitos e deveres individuais e coletivos', 2),
    ('con', 'c03', 'Remédios constitucionais', 3),
    ('con', 'c04', 'Direitos sociais', 4),
    ('con', 'c05', 'Nacionalidade', 5),
    ('con', 'c06', 'Direitos políticos e partidos', 6),
    ('con', 'c07', 'Organização do Estado e competências', 7),
    ('con', 'c08', 'Administração pública e servidores (arts. 37 a 41)', 8),
    ('con', 'c09', 'Poder Legislativo e processo legislativo', 9),
    ('con', 'c10', 'Poder Executivo', 10),
    ('con', 'c11', 'Poder Judiciário', 11),
    ('con', 'c12', 'Funções essenciais à Justiça', 12),
    ('con', 'c13', 'Controle de constitucionalidade', 13),
    ('con', 'c14', 'Defesa do Estado e das instituições', 14),
    ('con', 'c15', 'Tributação e orçamento na Constituição', 15),
    ('con', 'c16', 'Ordem econômica e social', 16),
    ('adm', 'a01', 'Princípios da Administração Pública', 1),
    ('adm', 'a02', 'Organização administrativa', 2),
    ('adm', 'a03', 'Poderes administrativos', 3),
    ('adm', 'a04', 'Atos administrativos', 4),
    ('adm', 'a05', 'Agentes públicos e Lei 8.112/1990', 5),
    ('adm', 'a06', 'Processo administrativo (Lei 9.784/1999)', 6),
    ('adm', 'a07', 'Licitações e contratos', 7),
    ('adm', 'a08', 'Serviços públicos e concessões', 8),
    ('adm', 'a09', 'Responsabilidade civil do Estado', 9),
    ('adm', 'a10', 'Controle da Administração', 10),
    ('adm', 'a11', 'Improbidade administrativa', 11),
    ('adm', 'a12', 'Bens públicos', 12),
    ('adm', 'a13', 'Intervenção do Estado na propriedade', 13),
    ('adm', 'a14', 'Acesso à informação e proteção de dados', 14)
on conflict (disciplina, codigo) do nothing;
create table if not exists diztudo.edital_cargos (
    id            bigserial primary key,
    arquivo_id    bigint not null references diztudo.acervo_arquivos(id) on delete cascade,
    cargo         text not null,
    cargo_chave   text not null,
    criado_em     timestamptz not null default now(),
    atualizado_em timestamptz not null default now(),
    unique (arquivo_id, cargo_chave)
);
create table if not exists diztudo.edital_blocos (
    id             bigserial primary key,
    cargo_id       bigint not null references diztudo.edital_cargos(id) on delete cascade,
    bloco          text check (bloco in ('basicos', 'especificos', 'especializados', 'complementares')),
    nome_original  text,
    questoes       smallint,
    ordem          smallint not null
);
create table if not exists diztudo.edital_conteudos (
    id             bigserial primary key,
    bloco_id       bigint not null references diztudo.edital_blocos(id) on delete cascade,
    disciplina     text references diztudo.disciplinas(codigo),
    nome_original  text not null,
    questoes       smallint,
    topicos        jsonb not null default '[]',
    ordem          smallint not null
);
create index if not exists edital_blocos_cargo on diztudo.edital_blocos (cargo_id);
create index if not exists edital_conteudos_bloco on diztudo.edital_conteudos (bloco_id);
alter table diztudo.acervo_incidencia add column if not exists bloco text not null default '';
alter table diztudo.acervo_incidencia drop constraint if exists acervo_incidencia_pkey;
alter table diztudo.acervo_incidencia add primary key (banca, evento, disciplina, assunto, bloco);
grant select on diztudo.disciplinas, diztudo.assuntos to diztudo_api;
grant select, insert, update, delete on diztudo.edital_cargos, diztudo.edital_blocos, diztudo.edital_conteudos to diztudo_api;
grant usage, select on sequence diztudo.edital_cargos_id_seq, diztudo.edital_blocos_id_seq, diztudo.edital_conteudos_id_seq to diztudo_api;
commit;
