-- Estrutura das bases de questões antes da carga (06/12/2026, bases ainda vazias):
--   1. A questão pertence ao CONCURSO (acervo_eventos.concurso_id do central), não ao evento: no agregador cada cargo é
--      um evento, e a mesma questão de um concurso com 10 cargos seria guardada e contada 10 vezes. cadernos e questoes
--      ganham concurso_id; questoes perde evento_id (o evento fica no caderno).
--   2. Sem a coluna busca: o índice de semelhança é de expressão, sobre diztudo.busca(enunciado, alternativas), uma
--      função imutável desta base (o texto deixa de ser guardado duas vezes).
--   3. cadernos ganha data_prova (data de aplicação, quando o central souber) e taxonomia_versao (lista de disciplinas
--      e assuntos usada na classificação, para saber o que reclassificar quando ela mudar). cargo_id passa a ser
--      preenchido pela classificação.
-- Se já houver linhas (gravadas antes desta migração), concurso_id recebe o evento_id como concurso provisório; o
-- comando de reclassificação ou a conferência central × bases acertam depois.
begin;
create extension if not exists pg_trgm with schema public;

create or replace function diztudo.busca(enunciado text, alternativas jsonb) returns text
    language sql immutable parallel safe set search_path = '' as $$
    select left(btrim(regexp_replace(regexp_replace(
        translate(lower(coalesce(enunciado, '') || ' ' ||
            coalesce((select string_agg(x, ' ') from jsonb_array_elements_text(case when jsonb_typeof(alternativas) = 'array' then alternativas else '[]'::jsonb end) as x), '')),
            'áàâãäåéèêëíìîïóòôõöúùûüçñýÿ', 'aaaaaaeeeeiiiiooooouuuucnyy'),
        '[^a-z0-9]+', ' ', 'g'), ' +', ' ', 'g')), 500)
$$;

alter table diztudo.cadernos add column if not exists concurso_id integer;
alter table diztudo.cadernos add column if not exists data_prova date;
alter table diztudo.cadernos add column if not exists taxonomia_versao text;
update diztudo.cadernos set concurso_id = evento_id where concurso_id is null;
alter table diztudo.cadernos alter column concurso_id set not null;
create index if not exists cadernos_concurso on diztudo.cadernos (concurso_id);

alter table diztudo.questoes add column if not exists concurso_id integer;
update diztudo.questoes q set concurso_id = c.concurso_id from diztudo.cadernos c where c.arquivo_id = q.arquivo_id and q.concurso_id is null;
alter table diztudo.questoes alter column concurso_id set not null;
drop index if exists diztudo.questoes_evento_hash;
alter table diztudo.questoes drop column if exists evento_id;
create index if not exists questoes_concurso_hash on diztudo.questoes (concurso_id, hash);

drop index if exists diztudo.questoes_texto_busca;
alter table diztudo.questoes_texto drop column if exists busca;
create index if not exists questoes_texto_busca on diztudo.questoes_texto using gin (diztudo.busca(enunciado, alternativas) public.gin_trgm_ops);

grant execute on function diztudo.busca(text, jsonb) to diztudo_api;
commit;
