-- Preparação da taxonomia (PD0022) no banco, em vez da planilha mestre: um lugar só para revisar, auditar, homologar e
-- importar. Nada aqui é usado pelo portal; a importação para diztudo.disciplinas/assuntos (e as referências da 033)
-- lê destas tabelas depois da homologação do Diego.
--
-- tax_prep_disciplinas / tax_prep_catalogo: catálogo candidato (carga inicial: abas Disciplinas v34 e Catálogo candidato v34).
-- tax_prep_pares: um par (rótulo do bloco no edital, texto do tópico) por linha, com o parecer e as chaves candidatas.
--   As ocorrências são recalculadas de diztudo.edital_conteudos (tax_prep_atualizar_ocorrencias), então pares de editais
--   extraídos depois do universo congelado v31 entram como 'novo'.
-- tax_prep_cargas: sementes já carregadas (backend/sementes/taxonomia_*.json.gz, na manutenção).
-- tax_prep_historico: cada mudança de parecer, chaves ou situação, com quem fez e quando (trilha da auditoria).
begin;

create table if not exists diztudo.tax_prep_disciplinas (
    codigo        text primary key,
    nome          text not null,
    area          text,
    uso           text,
    origem        text,
    situacao      text not null default 'candidata' check (situacao in ('vigente', 'candidata', 'homologada', 'descartada')),
    atualizado_em timestamptz not null default now()
);

create table if not exists diztudo.tax_prep_catalogo (
    disciplina    text not null,
    codigo        text not null,
    nome          text not null,
    pai           text,
    nivel         smallint,
    papel         text,
    elegivel      boolean,
    origem        text,
    observacao    text,
    situacao      text not null default 'candidato' check (situacao in ('vigente', 'candidato', 'homologado', 'descartado')),
    atualizado_em timestamptz not null default now(),
    primary key (disciplina, codigo)
);

create table if not exists diztudo.tax_prep_pares (
    id            bigserial primary key,
    rotulo        text not null,
    texto         text not null,
    ocorrencias   integer not null default 0,
    origem        text not null check (origem in ('incremental', 'exato', 'grupo_texto', 'novo')),
    fonte         text,                         -- aba e linha da planilha mestre de onde veio o parecer
    parecer       text,                         -- Folha, Pai, Composto, Parcial, Lacuna candidata, Contexto, Disciplina...
    chaves        text[] not null default '{}', -- disciplina:código do catálogo
    conceitos     text,
    justificativa text,
    -- pendente: sem parecer; proposto: parecer feito, ainda não validado; confirmado: validado; ajustar: parecer a corrigir;
    -- lacuna: o catálogo não tem o conceito; fora_de_escopo: não é conteúdo de prova (cabeçalho, instrução, bibliografia...)
    situacao      text not null default 'pendente'
                  check (situacao in ('pendente', 'proposto', 'confirmado', 'ajustar', 'lacuna', 'fora_de_escopo')),
    etapa         smallint,                     -- etapa do plano em que a situação foi decidida (1 incremental, 2 validação...)
    homologado_em timestamptz,                  -- homologação do Diego (etapa 4)
    revisor       text,                         -- claude, chatgpt, diego
    revisado_em   timestamptz,
    observacao    text,
    unique (rotulo, texto)
);
-- Cargas feitas a partir das sementes do repositório (cada arquivo uma vez só; a carga nunca sobrescreve revisão feita no banco).
create table if not exists diztudo.tax_prep_cargas (
    arquivo      text primary key,
    carregado_em timestamptz not null default now(),
    resumo       jsonb
);

create index if not exists tax_prep_pares_situacao on diztudo.tax_prep_pares (origem, situacao);

create table if not exists diztudo.tax_prep_historico (
    id      bigserial primary key,
    par_id  bigint not null references diztudo.tax_prep_pares(id) on delete cascade,
    antes   jsonb,
    depois  jsonb,
    revisor text,
    em      timestamptz not null default now()
);

create or replace function diztudo.tax_prep_registrar() returns trigger language plpgsql as $$
begin
    if (old.parecer, old.chaves, old.situacao, old.conceitos) is distinct from (new.parecer, new.chaves, new.situacao, new.conceitos) then
        insert into diztudo.tax_prep_historico (par_id, antes, depois, revisor)
        values (new.id,
                jsonb_build_object('parecer', old.parecer, 'chaves', old.chaves, 'situacao', old.situacao, 'conceitos', old.conceitos),
                jsonb_build_object('parecer', new.parecer, 'chaves', new.chaves, 'situacao', new.situacao, 'conceitos', new.conceitos),
                new.revisor);
    end if;
    return new;
end $$;
drop trigger if exists tax_prep_pares_historico on diztudo.tax_prep_pares;
create trigger tax_prep_pares_historico after update on diztudo.tax_prep_pares
    for each row execute function diztudo.tax_prep_registrar();

-- Ocorrências atuais de cada par nos editais extraídos; pares que ainda não existem entram como 'novo' (pendente).
create or replace function diztudo.tax_prep_atualizar_ocorrencias() returns table (novos integer, atualizados integer) language plpgsql as $$
declare n_novos integer; n_atual integer;
begin
    create temporary table if not exists tax_prep_atual on commit drop as
        select c.nome_original as rotulo, t.texto, count(*)::integer as n
          from diztudo.edital_conteudos c
          cross join lateral (select x #>> '{}' as texto from jsonb_array_elements(c.topicos) x where jsonb_typeof(x) = 'string') t
         group by 1, 2;
    update diztudo.tax_prep_pares p set ocorrencias = coalesce(a.n, 0)
      from (select p2.id, a2.n from diztudo.tax_prep_pares p2 left join tax_prep_atual a2 on a2.rotulo = p2.rotulo and a2.texto = p2.texto) a
     where a.id = p.id and p.ocorrencias is distinct from coalesce(a.n, 0);
    get diagnostics n_atual = row_count;
    insert into diztudo.tax_prep_pares (rotulo, texto, ocorrencias, origem)
    select a.rotulo, a.texto, a.n, 'novo' from tax_prep_atual a
    on conflict (rotulo, texto) do nothing;
    get diagnostics n_novos = row_count;
    drop table if exists tax_prep_atual;
    return query select n_novos, n_atual;
end $$;

-- Painel: pares e ocorrências por origem e situação.
create or replace view diztudo.tax_prep_cobertura as
select origem, situacao, count(*) as pares, sum(ocorrencias) as ocorrencias,
       round(100.0 * sum(ocorrencias) / nullif(sum(sum(ocorrencias)) over (), 0), 2) as pct_ocorrencias
  from diztudo.tax_prep_pares group by origem, situacao;

-- Chaves dos pares que não existem no catálogo de preparação (conferência de integridade).
create or replace view diztudo.tax_prep_chaves_orfas as
select p.id, p.rotulo, p.texto, k.chave
  from diztudo.tax_prep_pares p
  cross join lateral unnest(p.chaves) as k(chave)
 where not exists (select 1 from diztudo.tax_prep_catalogo c where c.disciplina || ':' || c.codigo = k.chave)
   and not exists (select 1 from diztudo.tax_prep_disciplinas d where d.codigo = split_part(k.chave, ':', 1) and split_part(k.chave, ':', 2) = d.codigo);

grant select, insert, update on diztudo.tax_prep_disciplinas, diztudo.tax_prep_catalogo, diztudo.tax_prep_pares, diztudo.tax_prep_cargas,
    diztudo.tax_prep_historico to diztudo_api;
grant select on diztudo.tax_prep_cobertura, diztudo.tax_prep_chaves_orfas to diztudo_api;
grant usage, select on sequence diztudo.tax_prep_pares_id_seq, diztudo.tax_prep_historico_id_seq to diztudo_api;
grant execute on function diztudo.tax_prep_atualizar_ocorrencias() to diztudo_api;

commit;
