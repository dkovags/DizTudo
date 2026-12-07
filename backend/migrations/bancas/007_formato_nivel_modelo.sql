-- bancas/007 (aplicar nas 6 bases): formato da prova, nível do cargo e modelo de IA em cada caderno; tipo de cada questão.
--   cadernos.formato    certo_errado, multipla ou misto (detectado no texto do caderno)
--   cadernos.nivel      fundamental, medio ou superior (pela descrição do cargo e pelo edital; nulo se incerto)
--   cadernos.modelo_ia  provedor:modelo que classificou (ex.: gemini:gemini-3.5-flash), ao lado de taxonomia_versao,
--                       para saber o que reclassificar quando o modelo ou a taxonomia mudarem
--   questoes.tipo       certo_errado, multipla_4, multipla_5 ou multipla (alternativas em outro número)
begin;
alter table diztudo.cadernos
    add column if not exists formato text check (formato in ('certo_errado', 'multipla', 'misto')),
    add column if not exists nivel text check (nivel in ('fundamental', 'medio', 'superior')),
    add column if not exists modelo_ia text;
alter table diztudo.questoes
    add column if not exists tipo text check (tipo in ('certo_errado', 'multipla_4', 'multipla_5', 'multipla'));
commit;
