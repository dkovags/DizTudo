-- Etapa 3 da taxonomia (PD0022): conceito canônico para assuntos que aparecem em mais de uma disciplina.
-- Decisão do Diego: um assunto pode fazer parte do conteúdo de várias disciplinas (N:N), com um conceito canônico e
-- sem duplicar questões. Na preparação, o conceito duplicado continua no catálogo (papel 'Alias') e aponta para o
-- canônico em "canonico" ('disciplina:codigo'). Na importação, o alias vira apenas a ligação assunto_disciplina do
-- canônico com a disciplina do alias (migração 033), e as chaves dos pares que apontam para o alias passam ao canônico.
begin;

alter table diztudo.tax_prep_catalogo add column if not exists canonico text;

comment on column diztudo.tax_prep_catalogo.canonico is
    'Chave disciplina:codigo do conceito canônico quando este registro é alias (assunto N:N); nulo quando é o próprio canônico.';

-- Conceitos N:N: cada canônico que tem alias, com todas as disciplinas em que aparece (a dele e a de cada alias).
create or replace view diztudo.tax_prep_canonicos as
select c.disciplina || ':' || c.codigo as canonico,
       c.nome,
       array_agg(distinct d.disciplina order by d.disciplina) as disciplinas,
       array_agg(distinct a.disciplina || ':' || a.codigo) filter (where a.codigo is not null) as aliases
  from diztudo.tax_prep_catalogo c
  left join diztudo.tax_prep_catalogo a on a.canonico = c.disciplina || ':' || c.codigo
  cross join lateral (select c.disciplina union select a.disciplina where a.disciplina is not null) d(disciplina)
 where c.canonico is null
 group by 1, 2
having count(a.codigo) > 0;

grant select on diztudo.tax_prep_canonicos to diztudo_api;

commit;
