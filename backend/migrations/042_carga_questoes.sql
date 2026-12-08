-- Carga das questões separadas nas bases antes da classificação (decisão do Diego em 08/12/2026, PD0021).
-- "carregado": caderno gravado na base com texto e gabarito, ainda sem disciplina e assunto em parte das questões
-- (as que já tinham classificação pronta entram classificadas). A classificação depois só preenche as duas colunas.
begin;
alter table diztudo.fila_questoes drop constraint if exists fila_questoes_situacao_check;
alter table diztudo.fila_questoes add constraint fila_questoes_situacao_check
    check (situacao in ('pendente', 'separado', 'revisar', 'sem_questoes', 'carregado', 'classificado', 'falhou'));
commit;
