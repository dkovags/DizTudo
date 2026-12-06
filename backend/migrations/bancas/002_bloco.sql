-- Bloco de conhecimento de cada questão (basicos, especificos, especializados, complementares; nulo = não identificado),
-- tirado do nome do caderno e dos títulos dentro dele.
begin;
alter table diztudo.acervo_questoes add column if not exists bloco text;
alter table diztudo.acervo_itens add column if not exists bloco text;
commit;
