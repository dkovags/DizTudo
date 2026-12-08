-- bancas/008 (aplicar nas 6 bases): gabarito normalizado em tabelas por fonte (decisão do Diego em 08/12/2026).
--   gabarito_definitivo      resposta do gabarito definitivo (depois dos recursos): A a E ou X (anulada)
--   gabarito_preliminar      resposta do gabarito preliminar: A a E (a anulação só vem no definitivo)
--   gabarito_sem_indicacao   resposta de arquivo de gabarito que não diz se é preliminar ou definitivo (a maioria dos
--                            arquivos do agregador): A a E ou X
--   Cada tabela tem a questão como chave primária e estrangeira (um para um, opcional): questão sem gabarito daquela
--   fonte é questão sem linha, sem nulos. C e E servem também ao certo/errado.
--   gabarito_vigente         visão com a resposta em uso: definitivo, senão sem indicação, senão preliminar; e se a
--                            resposta mudou do preliminar para o definitivo (alterada ou anulada)
--   Coerência                a resposta tem de servir ao tipo da questão (certo/errado: C, E ou X; múltipla de 4: A a
--                            D ou X), conferida por gatilho, porque o tipo fica em questoes.
--   Transição                as colunas gabarito, gabarito_fonte e gabarito_preliminar de questoes_texto continuam por
--                            enquanto, com um gatilho que copia para as tabelas novas o que o código anterior ao deploy
--                            ainda gravar nelas. A remoção das colunas e do gatilho fica para depois, com pedido do Diego.
begin;

do $$ begin
    create domain diztudo.resposta_definitiva as text check (value in ('A', 'B', 'C', 'D', 'E', 'X'));
exception when duplicate_object then null; end $$;
do $$ begin
    create domain diztudo.resposta_preliminar as text check (value in ('A', 'B', 'C', 'D', 'E'));
exception when duplicate_object then null; end $$;

create table if not exists diztudo.gabarito_definitivo (
    questao_id bigint primary key references diztudo.questoes(id) on delete cascade,
    resposta   diztudo.resposta_definitiva not null,
    lido_em    timestamptz not null default now()
);
create table if not exists diztudo.gabarito_preliminar (
    questao_id bigint primary key references diztudo.questoes(id) on delete cascade,
    resposta   diztudo.resposta_preliminar not null,
    lido_em    timestamptz not null default now()
);
create table if not exists diztudo.gabarito_sem_indicacao (
    questao_id bigint primary key references diztudo.questoes(id) on delete cascade,
    resposta   diztudo.resposta_definitiva not null,
    lido_em    timestamptz not null default now()
);
comment on table diztudo.gabarito_definitivo is 'Gabarito definitivo por questão (X = anulada); sem linha = ainda não encontrado';
comment on table diztudo.gabarito_preliminar is 'Gabarito preliminar por questão; sem linha = ainda não encontrado';
comment on table diztudo.gabarito_sem_indicacao is 'Gabarito de arquivo que não diz se é preliminar ou definitivo; sem linha = não encontrado';

-- a resposta serve ao tipo da questão? (tipo desconhecido ou "multipla" com outro número de alternativas: qualquer uma)
create or replace function diztudo.resposta_compativel(tipo text, resposta text) returns boolean
    language sql immutable as $$
    select case tipo
        when 'certo_errado' then resposta in ('C', 'E', 'X')
        when 'multipla_4' then resposta in ('A', 'B', 'C', 'D', 'X')
        else true end
$$;

create or replace function diztudo.gabarito_conferir() returns trigger language plpgsql as $$
declare t text;
begin
    select tipo into t from diztudo.questoes where id = new.questao_id;
    if not diztudo.resposta_compativel(t, new.resposta) then
        raise exception 'resposta % não serve a uma questão do tipo %', new.resposta, t using errcode = '23514';
    end if;
    return new;
end $$;
drop trigger if exists gabarito_conferir on diztudo.gabarito_definitivo;
create trigger gabarito_conferir before insert or update on diztudo.gabarito_definitivo for each row execute function diztudo.gabarito_conferir();
drop trigger if exists gabarito_conferir on diztudo.gabarito_preliminar;
create trigger gabarito_conferir before insert or update on diztudo.gabarito_preliminar for each row execute function diztudo.gabarito_conferir();
drop trigger if exists gabarito_conferir on diztudo.gabarito_sem_indicacao;
create trigger gabarito_conferir before insert or update on diztudo.gabarito_sem_indicacao for each row execute function diztudo.gabarito_conferir();

create or replace view diztudo.gabarito_vigente as
    select q.id as questao_id,
           coalesce(d.resposta, s.resposta, p.resposta) as resposta,
           case when d.questao_id is not null then 'definitivo' when s.questao_id is not null then 'gabarito' else 'preliminar' end as fonte,
           p.resposta as preliminar,
           d.resposta is not null and p.resposta is not null and d.resposta <> p.resposta as alterada
      from diztudo.questoes q
      left join diztudo.gabarito_definitivo d on d.questao_id = q.id
      left join diztudo.gabarito_sem_indicacao s on s.questao_id = q.id
      left join diztudo.gabarito_preliminar p on p.questao_id = q.id
     where d.questao_id is not null or s.questao_id is not null or p.questao_id is not null;

-- grava a resposta na tabela da fonte (usada pelo código e pelo gatilho de transição); incompatível com o tipo: ignora
create or replace function diztudo.gravar_gabarito(questao bigint, fonte text, resp text) returns void language plpgsql as $$
declare t text;
begin
    if resp is null then return; end if;
    select tipo into t from diztudo.questoes where id = questao;
    if not diztudo.resposta_compativel(t, resp) then return; end if;
    if fonte = 'definitivo' then
        insert into diztudo.gabarito_definitivo (questao_id, resposta) values (questao, resp)
        on conflict (questao_id) do update set resposta = excluded.resposta, lido_em = now() where diztudo.gabarito_definitivo.resposta <> excluded.resposta;
    elsif fonte = 'preliminar' then
        if resp = 'X' then return; end if;   -- anulação não existe no preliminar
        insert into diztudo.gabarito_preliminar (questao_id, resposta) values (questao, resp)
        on conflict (questao_id) do update set resposta = excluded.resposta, lido_em = now() where diztudo.gabarito_preliminar.resposta <> excluded.resposta;
    else
        insert into diztudo.gabarito_sem_indicacao (questao_id, resposta) values (questao, resp)
        on conflict (questao_id) do update set resposta = excluded.resposta, lido_em = now() where diztudo.gabarito_sem_indicacao.resposta <> excluded.resposta;
    end if;
end $$;

-- cópia do que já existe nas colunas antigas
select diztudo.gravar_gabarito(t.questao_id, coalesce(t.gabarito_fonte, 'gabarito'), t.gabarito) from diztudo.questoes_texto t where t.gabarito is not null;
select diztudo.gravar_gabarito(t.questao_id, 'preliminar', t.gabarito_preliminar) from diztudo.questoes_texto t where t.gabarito_preliminar is not null;

-- transição: o que o código anterior ainda gravar nas colunas antigas vai também para as tabelas novas
create or replace function diztudo.questoes_texto_gabarito_espelho() returns trigger language plpgsql as $$
begin
    perform diztudo.gravar_gabarito(new.questao_id, coalesce(new.gabarito_fonte, 'gabarito'), new.gabarito);
    perform diztudo.gravar_gabarito(new.questao_id, 'preliminar', new.gabarito_preliminar);
    return new;
end $$;
drop trigger if exists questoes_texto_gabarito_espelho on diztudo.questoes_texto;
create trigger questoes_texto_gabarito_espelho after insert or update of gabarito, gabarito_fonte, gabarito_preliminar on diztudo.questoes_texto
    for each row execute function diztudo.questoes_texto_gabarito_espelho();

grant select, insert, update, delete on diztudo.gabarito_definitivo, diztudo.gabarito_preliminar, diztudo.gabarito_sem_indicacao to diztudo_api;
grant select on diztudo.gabarito_vigente to diztudo_api;
grant execute on function diztudo.resposta_compativel(text, text), diztudo.gravar_gabarito(bigint, text, text) to diztudo_api;

commit;
