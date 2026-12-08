-- bancas/010 (aplicar nas 6 bases, depois do deploy de 6c17cff): remoção das colunas antigas, autorizada pelo Diego em
-- 08/12/2026, e coerência do concurso da questão.
--   Sai: questoes_texto.gabarito, gabarito_fonte e gabarito_preliminar (agora em gabarito_definitivo, gabarito_preliminar
--   e gabarito_sem_indicacao, bancas/008); questoes.disciplina e assunto (agora em classificacoes, bancas/009); os
--   gatilhos e funções de transição; o índice questoes_disciplina sai junto com as colunas.
--   Entra: gatilho que impede a questão de ter concurso diferente do caderno (questoes.concurso_id é cópia deliberada de
--   cadernos.concurso_id, mantida porque é a chave das consultas por concurso).
begin;

drop trigger if exists questoes_texto_gabarito_espelho on diztudo.questoes_texto;
drop function if exists diztudo.questoes_texto_gabarito_espelho();
drop trigger if exists questoes_classificacao_espelho on diztudo.questoes;
drop function if exists diztudo.questoes_classificacao_espelho();

alter table diztudo.questoes_texto drop column if exists gabarito, drop column if exists gabarito_fonte, drop column if exists gabarito_preliminar;
alter table diztudo.questoes drop column if exists disciplina, drop column if exists assunto;

create or replace function diztudo.questoes_concurso_do_caderno() returns trigger language plpgsql as $$
declare k bigint;
begin
    select concurso_id into k from diztudo.cadernos where arquivo_id = new.arquivo_id;
    if k is not null and k <> new.concurso_id then
        raise exception 'questão do caderno % com concurso % (o caderno é do concurso %)', new.arquivo_id, new.concurso_id, k using errcode = '23514';
    end if;
    return new;
end $$;
drop trigger if exists questoes_concurso_do_caderno on diztudo.questoes;
create trigger questoes_concurso_do_caderno before insert or update of arquivo_id, concurso_id on diztudo.questoes
    for each row execute function diztudo.questoes_concurso_do_caderno();

commit;
