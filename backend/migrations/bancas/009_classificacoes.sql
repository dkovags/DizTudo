-- bancas/009 (aplicar nas 6 bases): classificação das questões em tabela própria (decisão do Diego em 08/12/2026).
--   classificacoes   uma linha por questão classificada: disciplina e, quando houver, o assunto (folha da taxonomia).
--                    Questão ainda não classificada é questão sem linha: a classificação é um insert, e a questão (texto,
--                    número, hash) não é mais atualizada por ela. "fonte" diz quem classificou (claude:agendado,
--                    anthropic:claude-haiku-5-5, prontas, mesmo concurso...).
--   assunto nulo     significa classificada só até a disciplina (nenhuma folha serviu), não "falta classificar".
--   Domínios         os códigos vêm da taxonomia do banco central (outro banco, sem chave estrangeira possível): aqui
--                    só o formato; o código confere contra a taxonomia antes de gravar.
--   Transição        as colunas disciplina e assunto de questoes continuam por enquanto, com um gatilho que copia para
--                    classificacoes o que o código anterior ao deploy ainda gravar nelas. A remoção das colunas e do
--                    gatilho fica para depois, com pedido do Diego.
begin;

do $$ begin
    create domain diztudo.codigo_disciplina as text check (value ~ '^[a-z][a-z0-9_]{1,15}$');
exception when duplicate_object then null; end $$;
do $$ begin
    create domain diztudo.codigo_assunto as text check (value ~ '^[a-z0-9][a-z0-9_.]{0,31}$');
exception when duplicate_object then null; end $$;

create table if not exists diztudo.classificacoes (
    questao_id      bigint primary key references diztudo.questoes(id) on delete cascade,
    disciplina      diztudo.codigo_disciplina not null,
    assunto         diztudo.codigo_assunto,
    fonte           text not null check (length(fonte) between 1 and 80),
    classificado_em timestamptz not null default now()
);
create index if not exists classificacoes_disciplina on diztudo.classificacoes (disciplina, assunto);
comment on table diztudo.classificacoes is 'Classificação por questão (sem linha = não classificada; assunto nulo = só a disciplina)';

-- grava (ou troca) a classificação; sem disciplina, não faz nada
create or replace function diztudo.gravar_classificacao(questao bigint, disc text, assu text, fonte_ text) returns void language plpgsql as $$
begin
    if disc is null then return; end if;
    insert into diztudo.classificacoes (questao_id, disciplina, assunto, fonte) values (questao, disc, assu, coalesce(nullif(fonte_, ''), 'desconhecida'))
    on conflict (questao_id) do update set disciplina = excluded.disciplina, assunto = excluded.assunto, fonte = excluded.fonte, classificado_em = now()
     where (diztudo.classificacoes.disciplina, diztudo.classificacoes.assunto) is distinct from (excluded.disciplina, excluded.assunto);
end $$;

-- cópia do que já existe nas colunas antigas
select diztudo.gravar_classificacao(q.id, q.disciplina, q.assunto, coalesce(c.modelo_ia, 'anterior'))
  from diztudo.questoes q left join diztudo.cadernos c on c.arquivo_id = q.arquivo_id where q.disciplina is not null;

-- transição: o que o código anterior ainda gravar em questoes.disciplina/assunto vai também para classificacoes
create or replace function diztudo.questoes_classificacao_espelho() returns trigger language plpgsql as $$
begin
    perform diztudo.gravar_classificacao(new.id, new.disciplina, new.assunto,
        coalesce((select modelo_ia from diztudo.cadernos where arquivo_id = new.arquivo_id), 'anterior'));
    return new;
end $$;
drop trigger if exists questoes_classificacao_espelho on diztudo.questoes;
create trigger questoes_classificacao_espelho after insert or update of disciplina, assunto on diztudo.questoes
    for each row execute function diztudo.questoes_classificacao_espelho();

grant select, insert, update, delete on diztudo.classificacoes to diztudo_api;
grant execute on function diztudo.gravar_classificacao(bigint, text, text, text) to diztudo_api;

commit;
