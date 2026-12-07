-- PD0022. Esta migração prepara a carga; a execução depende de homologação.
begin;
alter table diztudo.assuntos add column if not exists nivel smallint,
    add column if not exists elegivel boolean not null default true,
    add column if not exists origem text;

create table if not exists diztudo.assunto_disciplina (
    disciplina text references diztudo.disciplinas,
    assunto_disciplina text,
    assunto_codigo text,
    primary key (disciplina, assunto_disciplina, assunto_codigo),
    foreign key (assunto_disciplina, assunto_codigo) references diztudo.assuntos
);
create table if not exists diztudo.assunto_alias (
    alias_disciplina text references diztudo.disciplinas,
    alias_codigo text,
    pai text,
    nome text not null,
    canonico_disciplina text not null,
    canonico_codigo text not null,
    primary key (alias_disciplina, alias_codigo),
    foreign key (canonico_disciplina, canonico_codigo) references diztudo.assuntos
);
create table if not exists diztudo.edital_topico_assuntos (
    topico_id bigint not null references diztudo.edital_topicos on delete cascade,
    disciplina text not null references diztudo.disciplinas,
    assunto text check (assunto <> ''),
    ativo boolean not null default true,
    foreign key (disciplina, assunto) references diztudo.assuntos
);
create unique index if not exists edital_topico_assuntos_chave
    on diztudo.edital_topico_assuntos (topico_id, disciplina, coalesce(assunto,''));
create index if not exists edital_topico_assuntos_busca on diztudo.edital_topico_assuntos (disciplina, assunto);

-- Uma revisão na preparação só passa a valer para editais novos depois da carga.
create table if not exists diztudo.tax_pares_publicados (
    par_id bigint primary key references diztudo.tax_prep_pares,
    chaves jsonb not null
);
grant select on diztudo.tax_pares_publicados to diztudo_api;
create or replace view diztudo.tax_chaves_publicadas as
select p.rotulo,p.texto,k.disciplina,k.assunto,k.ordem from diztudo.tax_pares_publicados v
join diztudo.tax_prep_pares p on p.id=v.par_id
cross join lateral jsonb_to_recordset(v.chaves) k(disciplina text,assunto text,ordem bigint);
grant select on diztudo.tax_chaves_publicadas to diztudo_api;

-- Mantém a ordem original mesmo quando duas chaves convergem após a tradução.
create or replace view diztudo.tax_chaves_carga as
with resolvidas as (
    select p.id, coalesce(c.canonico,k.chave) chave, k.ordem
    from diztudo.tax_prep_pares p
    cross join lateral unnest(p.chaves) with ordinality k(chave,ordem)
    left join diztudo.tax_prep_catalogo c on c.disciplina||':'||c.codigo=k.chave and c.papel='Alias'
    where p.situacao='confirmado' and p.homologado_em is not null
)
select id, split_part(chave,':',1) disciplina, nullif(split_part(chave,':',2),split_part(chave,':',1)) assunto,
       min(ordem) ordem, count(*) multiplicidade
from resolvidas group by id,chave;

grant select on diztudo.tax_chaves_carga to diztudo_api;
grant insert on diztudo.edital_topico_assuntos to diztudo_api;
grant select on diztudo.assunto_disciplina,diztudo.assunto_alias,diztudo.edital_topico_assuntos to diztudo_api;
create or replace function diztudo.tax_carregar(simular boolean default true)
returns jsonb language plpgsql as $$
declare
    resumo jsonb;
    primeira boolean;
    arquivo_carga text := 'importacao:' || clock_timestamp();
begin
    if simular is null then raise exception 'Informe o modo da carga'; end if;
    perform pg_advisory_xact_lock(22,38);
    lock table diztudo.tax_prep_catalogo, diztudo.tax_prep_disciplinas, diztudo.tax_prep_pares,
        diztudo.edital_topicos, diztudo.edital_conteudos, diztudo.assuntos, diztudo.disciplinas
        in share row exclusive mode;
    primeira := not exists(select from diztudo.tax_prep_cargas h where h.arquivo like 'importacao:%' and h.resumo->>'simulacao'='false');
    if exists(select from diztudo.tax_prep_chaves_orfas o join diztudo.tax_prep_pares p on p.id=o.id
        where primeira or (p.homologado_em is not null and p.situacao='confirmado'))
       or exists(select from diztudo.tax_prep_disciplinas where primeira and situacao not in ('homologada','vigente'))
       or exists(select from diztudo.tax_prep_catalogo where primeira and situacao not in ('homologado','vigente'))
       or exists(select from diztudo.tax_prep_pares where (primeira and (homologado_em is null or situacao <> 'confirmado')) or (homologado_em is not null and situacao='confirmado' and cardinality(chaves)=0))
       then raise exception 'Preparação incompleta ou sem homologação'; end if;
    if exists(select from diztudo.tax_prep_catalogo c
        left join diztudo.tax_prep_disciplinas d on d.codigo=c.disciplina
        left join diztudo.tax_prep_catalogo p on (p.disciplina,p.codigo)=(c.disciplina,c.pai)
        left join diztudo.tax_prep_catalogo a on a.disciplina||':'||a.codigo=c.canonico
        where c.situacao in ('homologado','vigente') and (d.codigo is null or d.situacao not in ('homologada','vigente') or (c.papel='Folha' and (p.papel is distinct from 'Pai' or p.situacao not in ('homologado','vigente')))
        or (c.papel='Pai' and c.pai is not null)
        or (c.papel='Alias' and (coalesce(a.papel,'') not in ('Pai','Folha') or a.situacao not in ('homologado','vigente')))))
        then raise exception 'Hierarquia ou referência inválida'; end if;

    create temporary table tax_ligacoes on commit drop as
        select t.id topico_id,t.conteudo_id,k.* from diztudo.edital_topicos t
        join diztudo.edital_conteudos c on c.id=t.conteudo_id
        join diztudo.tax_prep_pares p on (p.rotulo,p.texto)=(c.nome_original,t.texto)
        join diztudo.tax_chaves_carga k on k.id=p.id;
    create index on tax_ligacoes(topico_id);
    if primeira and exists(select from diztudo.edital_topicos t where not exists
        (select from tax_ligacoes l where l.topico_id=t.id)) then raise exception 'Tópico sem par carregável'; end if;
    create index on tax_ligacoes(topico_id,disciplina,assunto);
    analyze tax_ligacoes;
    create temporary table tax_nomes on commit drop as
        with rotulos as (
            select p.rotulo,min(k.disciplina) codigo from diztudo.tax_prep_pares p
            join diztudo.tax_chaves_carga k on k.id=p.id group by p.rotulo
            having count(distinct k.disciplina)=1 and
                sum(case when k.ordem=1 then p.ocorrencias else 0 end)>=3
        ), nomes as (
            select codigo,nome from diztudo.tax_prep_disciplinas union all select codigo,rotulo from rotulos
        )
        select distinct codigo,translate(lower(trim(nome)),'áàâãäéèêëíìîïóòôõöúùûüç','aaaaaeeeeiiiiooooouuuuc') nome from nomes
        union select codigo,unnest(apelidos) from diztudo.disciplinas;
    create temporary table tax_dados_disc on commit drop as
        select p.codigo,p.nome,translate(lower(p.area),'áâãéêíóôõúç','aaaeeiooouc') area,
            array(select n.nome from tax_nomes n where n.codigo=p.codigo order by n.nome) apelidos,
            case when d.codigo is null then (select coalesce(max(ordem),0) from diztudo.disciplinas)
                + row_number() over(partition by d.codigo is null order by p.area,p.nome,p.codigo) else d.ordem end ordem
        from diztudo.tax_prep_disciplinas p left join diztudo.disciplinas d using(codigo) where p.situacao in ('homologada','vigente');
    create temporary table tax_predominantes on commit drop as
        select distinct on (conteudo_id) conteudo_id,disciplina from tax_ligacoes where ordem=1
        group by conteudo_id,disciplina order by conteudo_id,count(*) desc,disciplina;
    if exists(select from tax_ligacoes l where not exists(select from diztudo.tax_prep_disciplinas d where d.codigo=l.disciplina and d.situacao in ('vigente','homologada'))
        or (l.assunto is not null and not exists(select from diztudo.tax_prep_catalogo c
        where (c.disciplina,c.codigo)=(l.disciplina,l.assunto) and c.situacao in ('vigente','homologado') and c.papel in ('Pai','Folha'))))
        then raise exception 'Chave aponta para um conceito não carregável'; end if;
    select jsonb_build_object(
        'simulacao',simular,'disciplinas',(select count(*) from tax_dados_disc),
        'assuntos',(select count(*) from diztudo.tax_prep_catalogo where situacao in ('vigente','homologado') and papel in ('Pai','Folha')),
        'pais',(select count(*) from diztudo.tax_prep_catalogo where situacao in ('vigente','homologado') and papel='Pai'),
        'folhas',(select count(*) from diztudo.tax_prep_catalogo where situacao in ('vigente','homologado') and papel='Folha'),
        'topicos',(select count(distinct topico_id) from tax_ligacoes),
        'vinculos_disciplina',(select count(distinct (disciplina,canonico)) from diztudo.tax_prep_catalogo where situacao in ('vigente','homologado') and papel='Alias'),
        'aliases',(select count(*) from diztudo.tax_prep_catalogo where situacao in ('vigente','homologado') and papel='Alias'),
        'ligacoes',(select count(*) from tax_ligacoes),
        'pares_deduplicados',(select jsonb_agg(distinct id) from tax_ligacoes where multiplicidade>1),
        'apelidos',(select jsonb_object_agg(codigo,apelidos) from tax_dados_disc),
        'apelidos_ambiguos',(select jsonb_agg(nome order by nome) from
            (select nome from tax_nomes group by nome having count(*)>1) a),
        'topicos_preenchidos_alterados',(select count(*) from diztudo.edital_topicos t join tax_ligacoes l
            on t.id=l.topico_id and l.ordem=1 where (t.disciplina is not null or t.assunto is not null)
            and (t.disciplina,t.assunto) is distinct from (l.disciplina,l.assunto))
    ) into resumo;
    if not simular then
        -- O registro do lote conserva a situação anterior inclusive das chaves ainda ausentes.
        resumo := resumo || jsonb_build_object('antes',jsonb_build_object(
            'disciplinas',(select jsonb_object_agg(p.codigo,to_jsonb(d)) from tax_dados_disc p left join diztudo.disciplinas d using(codigo)),
            'assuntos',(select jsonb_object_agg(p.disciplina||':'||p.codigo,to_jsonb(a)) from diztudo.tax_prep_catalogo p
                left join diztudo.assuntos a using(disciplina,codigo) where p.situacao in ('vigente','homologado') and p.papel in ('Pai','Folha')),
            'topicos',(select jsonb_agg(jsonb_build_array(t.id,t.disciplina,t.assunto)) from diztudo.edital_topicos t join tax_ligacoes l
                on l.topico_id=t.id and l.ordem=1 where (t.disciplina,t.assunto) is distinct from (l.disciplina,l.assunto)),
            'conteudos_sem_disciplina',(select jsonb_agg(c.id) from diztudo.edital_conteudos c join tax_predominantes p on c.id=p.conteudo_id where c.disciplina is null)));
        insert into diztudo.disciplinas(codigo,nome,area,apelidos,ordem,ativa)
            select codigo,nome,area,apelidos,ordem,true from tax_dados_disc
            on conflict(codigo) do update set nome=excluded.nome,area=excluded.area,apelidos=excluded.apelidos,ativa=true;
        insert into diztudo.assuntos(disciplina,codigo,nome,pai,nivel,elegivel,origem,ordem,ativo)
            select disciplina,codigo,nome,pai,nivel,elegivel,origem,row_number() over(partition by disciplina,pai order by codigo),true
            from diztudo.tax_prep_catalogo where situacao in ('vigente','homologado') and papel in ('Pai','Folha') order by nivel,codigo
            on conflict(disciplina,codigo) do update set nome=excluded.nome,pai=excluded.pai,nivel=excluded.nivel,
                elegivel=excluded.elegivel,origem=excluded.origem,ordem=excluded.ordem,ativo=true;
        insert into diztudo.assunto_alias select disciplina,codigo,pai,nome,split_part(canonico,':',1),split_part(canonico,':',2)
            from diztudo.tax_prep_catalogo where situacao in ('vigente','homologado') and papel='Alias' on conflict(alias_disciplina,alias_codigo) do update
            set nome=excluded.nome,pai=excluded.pai,canonico_disciplina=excluded.canonico_disciplina,canonico_codigo=excluded.canonico_codigo;
        insert into diztudo.assunto_disciplina select alias_disciplina,canonico_disciplina,canonico_codigo
            from diztudo.assunto_alias on conflict do nothing;
        update diztudo.edital_topico_assuntos v set ativo=false where v.ativo
            and exists(select from tax_ligacoes l where l.topico_id=v.topico_id)
            and not exists(select from tax_ligacoes l where (l.topico_id,l.disciplina)=(v.topico_id,v.disciplina)
                and l.assunto is not distinct from v.assunto);
        insert into diztudo.edital_topico_assuntos(topico_id,disciplina,assunto)
            select topico_id,disciplina,assunto from tax_ligacoes
            on conflict(topico_id,disciplina,coalesce(assunto,'')) do update set ativo=true where not edital_topico_assuntos.ativo;
        update diztudo.edital_topicos t set disciplina=l.disciplina,assunto=l.assunto from tax_ligacoes l
            where t.id=l.topico_id and l.ordem=1 and (t.disciplina,t.assunto) is distinct from (l.disciplina,l.assunto);
        update diztudo.edital_conteudos c set disciplina=p.disciplina from tax_predominantes p
            where c.id=p.conteudo_id and c.disciplina is null;
        if exists(select from tax_ligacoes l where not exists(select from diztudo.edital_topico_assuntos v
            where v.ativo and (v.topico_id,v.disciplina)=(l.topico_id,l.disciplina) and v.assunto is not distinct from l.assunto))
            then raise exception 'Carga incompleta de vínculos'; end if;
        insert into diztudo.tax_pares_publicados(par_id,chaves)
            select id,jsonb_agg(jsonb_build_object('disciplina',disciplina,'assunto',assunto,'ordem',ordem) order by ordem)
            from diztudo.tax_chaves_carga group by id on conflict(par_id) do update set chaves=excluded.chaves
            where tax_pares_publicados.chaves is distinct from excluded.chaves;
        update diztudo.tax_prep_disciplinas set situacao='vigente',atualizado_em=now() where situacao='homologada';
        update diztudo.tax_prep_catalogo set situacao='vigente',atualizado_em=now()
            where situacao='homologado' and papel in ('Pai','Folha','Alias');
    end if;
    insert into diztudo.tax_prep_cargas(arquivo,resumo) values(arquivo_carga,resumo);
    return resumo - 'antes';
end $$;
grant execute on function diztudo.tax_carregar(boolean) to diztudo_api;
commit;
