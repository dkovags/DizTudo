-- Migração 031: etapa de separação das questões (sem IA), antes da classificação (SG0036).
-- fila_questoes ganha as situações da carga em três etapas:
--   pendente      ainda não separado
--   separado      separação conferida: vai para a classificação (IA)
--   revisar       separação com problema (ver problemas): não vai para a IA até ser corrigida
--   sem_questoes  nenhuma questão reconhecível (PDF digitalizado, caderno de outro tipo)
--   classificado  questões gravadas na base
--   falhou        a classificação falhou 3 vezes
-- e o que a separação apurou: formato da prova, nível do cargo, quantas questões, problemas encontrados e quantas
-- respostas o gabarito do concurso trouxe para elas.
begin;
alter table diztudo.fila_questoes drop constraint if exists fila_questoes_situacao_check;
alter table diztudo.fila_questoes add constraint fila_questoes_situacao_check
    check (situacao in ('pendente', 'separado', 'revisar', 'sem_questoes', 'classificado', 'falhou'));
alter table diztudo.fila_questoes
    add column if not exists formato text check (formato in ('certo_errado', 'multipla', 'misto')),
    add column if not exists nivel text check (nivel in ('fundamental', 'medio', 'superior')),
    add column if not exists problemas text[] not null default '{}',
    add column if not exists com_gabarito smallint,
    add column if not exists separado_em timestamptz;
create index if not exists fila_questoes_separado on diztudo.fila_questoes (arquivo_id) where situacao = 'separado';
commit;
