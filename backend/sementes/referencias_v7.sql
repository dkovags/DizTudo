-- Dados de referência da planilha PD0022 v7.
-- Executar manualmente somente após a importação aprovada da taxonomia e a migração 033.
-- A chave estrangeira impede a inclusão se os conceitos ou disciplinas ainda não existirem.
begin;
insert into diztudo.assunto_disciplina
 (disciplina_exibicao, disciplina_canonica, assunto_canonico, incluir_filhos, contexto)
values ('mat','est','est02',true,'geral'),
       ('rlm','est','est02',true,'edital_composto')
on conflict (disciplina_exibicao, disciplina_canonica, assunto_canonico) do nothing;

insert into diztudo.assunto_alias
 (disciplina_legado,codigo_legado,disciplina_canonica,assunto_canonico)
values ('est','rlm11','est','est02')
on conflict (disciplina_legado,codigo_legado) do nothing;

-- est03: não referenciar todas as distribuições em Matemática.
-- A planilha v7 exige selecionar folhas compatíveis com o edital.
-- Não inferir essa seleção nesta carga inicial.
commit;
