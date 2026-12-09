-- Gerado em 09/12/2026 a partir das migrações 001 a 050 (pg_dump do esquema reconstruído). Usado só pela restauração da central.

CREATE FUNCTION diztudo.acervo_arquivos_categoria() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
begin
    new.categoria := diztudo.categoria_arquivo(new.tipo);
    return new;
end
$$;

CREATE FUNCTION diztudo.ano_do_codigo(p_evento text, p_url text) RETURNS smallint
    LANGUAGE sql IMMUTABLE
    AS $_$
    select coalesce(substring(p_evento from '(?:^|[^0-9])((?:19|20)[0-9]{2})(?:[^0-9]|$)')::smallint,
        case when p_evento ~ '[a-z]([0-9]{2})$' then (case when substring(p_evento from '([0-9]{2})$')::int <= 30 then 2000 else 1900 end
            + substring(p_evento from '([0-9]{2})$')::int)::smallint end,
        substring(p_url from '(?:^|[^0-9])((?:19|20)[0-9]{2})(?:[^0-9]|$)')::smallint)
$_$;

CREATE FUNCTION diztudo.atualizar_resumos() RETURNS void
    LANGUAGE plpgsql SECURITY DEFINER
    SET search_path TO 'diztudo', 'public'
    AS $$
begin
    refresh materialized view concurrently diztudo.mv_incidencia_ano;
    refresh materialized view concurrently diztudo.mv_incidencia_orgao;
    refresh materialized view concurrently diztudo.mv_incidencia_cargo;
    refresh materialized view concurrently diztudo.mv_edital_disciplinas;
    refresh materialized view concurrently diztudo.mv_edital_assuntos;
end
$$;

CREATE FUNCTION diztudo.categoria_arquivo(tipo text) RETURNS text
    LANGUAGE sql IMMUTABLE
    AS $$
    select case
        when tipo in ('edital_abertura', 'edital_retificacao', 'edital_outro') then 'edital'
        when tipo in ('prova_objetiva', 'prova_outro_tipo', 'discursiva') then 'prova'
        when tipo in ('gabarito', 'gabarito_preliminar', 'gabarito_definitivo', 'padrao_resposta') then 'gabarito'
        else 'outro'
    end
$$;

CREATE FUNCTION diztudo.registrar_expurgo() RETURNS jsonb
    LANGUAGE sql SECURITY DEFINER
    SET search_path TO 'diztudo', 'public'
    AS $_$
    with falhas as (
        select a.id, 'pdf'::text as etapa, f.tentativas, f.erro from diztudo.fila_pdf f join diztudo.acervo_arquivos a on a.id = f.arquivo_id where f.situacao = 'falhou'
        union all
        select a.id, 'texto', t.tentativas, t.erro from diztudo.fila_texto t join diztudo.acervo_arquivos a on a.id = t.arquivo_id where t.situacao = 'falhou'
          and not exists (select 1 from diztudo.fila_pdf p where p.arquivo_id = a.id and p.situacao = 'falhou')
    ), ins as (
        insert into diztudo.acervo_expurgo (arquivo_id, etapa, banca, evento, concurso_id, concurso, orgao, ano, tipo, nome_arquivo, url, tentativas, erro, causa, recuperavel)
        select a.id, x.etapa, a.banca, a.evento, e.concurso_id, coalesce(k.nome, e.nome), coalesce(o.nome, oe.nome), coalesce(e.ano, k.ano, diztudo.ano_do_codigo(a.evento, a.url)), a.tipo, a.nome_arquivo, a.url, x.tentativas, x.erro,
               -- nome com caractere inválido já na API da banca (Cebraspe publica de novo o mesmo arquivo com nome limpo)
               case when a.nome_arquivo like '%' || chr(65533) || '%' then 'nome_corrompido_na_fonte'
                    when a.nome_arquivo ~* '\.(mp4|avi|mov|wmv)$' then 'video'
                    when x.erro ~ '\(403\)|\(401\)' then 'acesso_negado_pela_fonte'
                    when x.erro ~ '\(404\)|\(410\)' then 'removido_da_fonte'
                    when x.erro ~* 'sem resposta|tempo|timeout|\(5\d\d\)' then 'fonte_sem_resposta'
                    when x.erro ~* 'não é um PDF' then 'link_nao_e_pdf'
                    when x.etapa = 'texto' and (x.erro is null or x.erro ~* 'sem texto|digitaliz|imagem|vazio') then 'pdf_sem_texto'
                    when x.erro ~* 'corromp|inválido|damaged|xref' then 'pdf_corrompido'
                    else 'outra' end,
               x.erro ~* 'sem resposta|tempo|timeout|\(5\d\d\)' or (x.etapa = 'texto' and (x.erro is null or x.erro ~* 'sem texto|digitaliz|imagem|vazio'))
          from falhas x
          join diztudo.acervo_arquivos a on a.id = x.id
          left join diztudo.acervo_eventos e on e.banca = a.banca and e.codigo = a.evento
          left join diztudo.concursos k on k.id = e.concurso_id
          left join diztudo.orgaos o on o.id = k.orgao_id
          left join diztudo.orgaos oe on oe.id = e.orgao_id
        on conflict (arquivo_id, etapa) do update set tentativas = excluded.tentativas, erro = excluded.erro, causa = excluded.causa,
            recuperavel = excluded.recuperavel, concurso_id = excluded.concurso_id, concurso = excluded.concurso, orgao = excluded.orgao, ano = excluded.ano
        returning etapa, causa)
    select coalesce(jsonb_object_agg(etapa || ':' || causa, n), '{}') from (select etapa, causa, count(*) n from ins group by 1, 2) y
$_$;

CREATE FUNCTION diztudo.sincronizar_filas() RETURNS jsonb
    LANGUAGE plpgsql SECURITY DEFINER
    SET search_path TO 'diztudo', 'public'
    AS $$
declare r jsonb;
begin
    -- documentos: um por sha256; o objeto preferido é o que já tem o texto no armazenamento
    insert into diztudo.documentos (sha256, banca, deposito, objeto, bytes, paginas, texto_armazenado)
    -- a banca do documento é a do armazenamento onde o PDF está (prefixo do objeto), não a do registro que o reaproveitou
    select distinct on (a.sha256) a.sha256, coalesce(nullif(split_part(a.objeto, '/', 1), ''), a.banca), coalesce(a.deposito, 1), a.objeto, a.bytes, a.paginas, coalesce(a.texto_armazenado, false)
      from diztudo.acervo_arquivos a
     where a.pdf_status = 'guardado' and a.objeto is not null and a.sha256 is not null
     order by a.sha256, coalesce(a.texto_armazenado, false) desc, a.id
    on conflict (sha256) do update set
        paginas = coalesce(diztudo.documentos.paginas, excluded.paginas),
        texto_armazenado = diztudo.documentos.texto_armazenado or (excluded.texto_armazenado and excluded.objeto = diztudo.documentos.objeto);
    update diztudo.acervo_arquivos a set documento_id = d.id
      from diztudo.documentos d where d.sha256 = a.sha256 and a.pdf_status = 'guardado' and a.documento_id is null;
    -- filas: só avançam (pendente → guardado/extraido; nunca o contrário)
    insert into diztudo.fila_pdf (arquivo_id, situacao, tentativas, erro)
    select id, pdf_status, coalesce(pdf_tentativas, 0), case when pdf_status <> 'guardado' then erro end
      from diztudo.acervo_arquivos where pdf_status in ('pendente', 'guardado', 'falhou', 'sem_espaco')
    on conflict (arquivo_id) do update set situacao = excluded.situacao, tentativas = greatest(diztudo.fila_pdf.tentativas, excluded.tentativas),
        erro = excluded.erro, atualizado_em = now()
     where diztudo.fila_pdf.situacao = 'pendente' and excluded.situacao <> 'pendente';
    insert into diztudo.fila_texto (arquivo_id, situacao, tentativas, erro, extraido_em)
    select id, status, coalesce(tentativas, 0), case when status <> 'extraido' then erro end, extraido_em
      from diztudo.acervo_arquivos where status in ('pendente', 'extraido', 'falhou')
    on conflict (arquivo_id) do update set situacao = excluded.situacao, tentativas = greatest(diztudo.fila_texto.tentativas, excluded.tentativas),
        erro = excluded.erro, extraido_em = coalesce(excluded.extraido_em, diztudo.fila_texto.extraido_em), atualizado_em = now()
     where diztudo.fila_texto.situacao = 'pendente' and excluded.situacao <> 'pendente';
    insert into diztudo.fila_questoes (arquivo_id, situacao, tentativas, questoes, base, gabarito_tentado_em)
    select id, coalesce(questoes_status, 'pendente'), coalesce(questoes_tentativas, 0), questoes, questoes_base, gabarito_tentado_em
      from diztudo.acervo_arquivos where questoes_status in ('classificado', 'falhou') or questoes_tentativas > 0 or gabarito_tentado_em is not null
    on conflict (arquivo_id) do update set situacao = excluded.situacao, tentativas = greatest(diztudo.fila_questoes.tentativas, excluded.tentativas),
        questoes = coalesce(excluded.questoes, diztudo.fila_questoes.questoes), base = coalesce(excluded.base, diztudo.fila_questoes.base),
        gabarito_tentado_em = greatest(excluded.gabarito_tentado_em, diztudo.fila_questoes.gabarito_tentado_em), atualizado_em = now()
     where diztudo.fila_questoes.situacao = 'pendente';
    select jsonb_build_object(
        'documentos', (select count(*) from diztudo.documentos),
        'arquivos_com_documento', (select count(*) from diztudo.acervo_arquivos where documento_id is not null),
        'fila_pdf', (select jsonb_object_agg(situacao, n) from (select situacao, count(*) n from diztudo.fila_pdf group by 1) x),
        'fila_texto', (select jsonb_object_agg(situacao, n) from (select situacao, count(*) n from diztudo.fila_texto group by 1) x),
        'fila_questoes', (select jsonb_object_agg(situacao, n) from (select situacao, count(*) n from diztudo.fila_questoes group by 1) x)) into r;
    return r;
end
$$;

CREATE FUNCTION diztudo.tax_carregar(simular boolean DEFAULT true) RETURNS jsonb
    LANGUAGE plpgsql
    AS $$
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

CREATE FUNCTION diztudo.tax_prep_atualizar_ocorrencias() RETURNS TABLE(novos integer, atualizados integer)
    LANGUAGE plpgsql
    AS $$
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

CREATE FUNCTION diztudo.tax_prep_registrar() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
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

CREATE TABLE diztudo.acervo_armazenamentos (
    banca text NOT NULL,
    endpoint text NOT NULL,
    regiao text DEFAULT 'us-east-1'::text NOT NULL,
    bucket text DEFAULT 'provas'::text NOT NULL,
    disparar boolean DEFAULT true NOT NULL,
    criado_em timestamp with time zone DEFAULT now() NOT NULL,
    ordem smallint DEFAULT 1 NOT NULL,
    credencial text DEFAULT 'banco'::text NOT NULL,
    prioridade smallint DEFAULT 1 NOT NULL,
    conferido_em timestamp with time zone,
    CONSTRAINT acervo_armazenamentos_prioridade_check CHECK (((prioridade >= 1) AND (prioridade <= 3)))
);

CREATE TABLE diztudo.acervo_arquivos (
    id bigint NOT NULL,
    banca text DEFAULT 'cebraspe'::text NOT NULL,
    evento text NOT NULL,
    nome_arquivo text NOT NULL,
    descricao text,
    tipo text NOT NULL,
    data_arquivo timestamp with time zone,
    url text NOT NULL,
    status text DEFAULT 'pendente'::text NOT NULL,
    texto text,
    paginas integer,
    bytes integer,
    sha256 text,
    erro text,
    tentativas integer DEFAULT 0 NOT NULL,
    extraido_em timestamp with time zone,
    criado_em timestamp with time zone DEFAULT now() NOT NULL,
    pdf_status text DEFAULT 'pendente'::text NOT NULL,
    objeto text,
    pdf_tentativas integer DEFAULT 0 NOT NULL,
    deposito smallint DEFAULT 1 NOT NULL,
    texto_gz bytea,
    questoes_status text,
    questoes smallint,
    questoes_tentativas smallint DEFAULT 0 NOT NULL,
    gabarito_tentado_em timestamp with time zone,
    texto_armazenado boolean DEFAULT false NOT NULL,
    categoria text NOT NULL,
    questoes_base text,
    documento_id bigint,
    pacote_id bigint,
    pacote_ordem smallint,
    CONSTRAINT acervo_arquivos_categoria_check CHECK ((categoria = ANY (ARRAY['edital'::text, 'prova'::text, 'gabarito'::text, 'outro'::text]))),
    CONSTRAINT acervo_arquivos_pdf_status_valido CHECK ((pdf_status = ANY (ARRAY['pendente'::text, 'guardado'::text, 'falhou'::text, 'ignorado'::text, 'sem_espaco'::text, 'pacote'::text]))),
    CONSTRAINT acervo_arquivos_questoes_status_valido CHECK (((questoes_status IS NULL) OR (questoes_status = ANY (ARRAY['classificado'::text, 'falhou'::text, 'sem_questoes'::text])))),
    CONSTRAINT acervo_arquivos_status_valido CHECK ((status = ANY (ARRAY['pendente'::text, 'extraido'::text, 'falhou'::text, 'ignorado'::text]))),
    CONSTRAINT acervo_arquivos_tipo_check CHECK ((tipo = ANY (ARRAY['edital_abertura'::text, 'edital_retificacao'::text, 'edital_outro'::text, 'prova_objetiva'::text, 'prova_outro_tipo'::text, 'discursiva'::text, 'gabarito'::text, 'gabarito_preliminar'::text, 'gabarito_definitivo'::text, 'padrao_resposta'::text, 'outro'::text])))
);

CREATE SEQUENCE diztudo.acervo_arquivos_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE diztudo.acervo_arquivos_id_seq OWNED BY diztudo.acervo_arquivos.id;

CREATE TABLE diztudo.acervo_backups (
    arquivo_id bigint NOT NULL,
    destino text NOT NULL,
    caminho text NOT NULL,
    situacao text DEFAULT 'ok'::text NOT NULL,
    bytes integer,
    tentativas smallint DEFAULT 1 NOT NULL,
    erro text,
    enviado_em timestamp with time zone DEFAULT now() NOT NULL,
    md5 text,
    bloqueado boolean DEFAULT false NOT NULL,
    conferido_em timestamp with time zone,
    CONSTRAINT acervo_backups_situacao_check CHECK ((situacao = ANY (ARRAY['ok'::text, 'falha'::text])))
);

CREATE TABLE diztudo.acervo_bases (
    id bigint NOT NULL,
    hash text NOT NULL,
    texto text NOT NULL
);

CREATE SEQUENCE diztudo.acervo_bases_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE diztudo.acervo_bases_id_seq OWNED BY diztudo.acervo_bases.id;

CREATE TABLE diztudo.acervo_eventos (
    banca text DEFAULT 'cebraspe'::text NOT NULL,
    codigo text NOT NULL,
    id_evento integer,
    nome text,
    nome_abreviado text,
    ano integer,
    fase text,
    cargos jsonb,
    atualizado_em timestamp with time zone DEFAULT now() NOT NULL,
    organizadora text,
    id integer NOT NULL,
    orgao_id integer,
    concurso_id integer,
    orgao_lido_em timestamp with time zone
);

ALTER TABLE diztudo.acervo_eventos ALTER COLUMN id ADD GENERATED BY DEFAULT AS IDENTITY (
    SEQUENCE NAME diztudo.acervo_eventos_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);

CREATE TABLE diztudo.acervo_expurgo (
    arquivo_id bigint NOT NULL,
    etapa text NOT NULL,
    banca text NOT NULL,
    evento text,
    concurso_id bigint,
    concurso text,
    orgao text,
    ano smallint,
    tipo text,
    nome_arquivo text,
    url text,
    tentativas smallint,
    erro text,
    causa text NOT NULL,
    recuperavel boolean DEFAULT false NOT NULL,
    observacao text,
    registrado_em timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT acervo_expurgo_causa_check CHECK ((causa = ANY (ARRAY['acesso_negado_pela_fonte'::text, 'removido_da_fonte'::text, 'fonte_sem_resposta'::text, 'link_nao_e_pdf'::text, 'pdf_sem_texto'::text, 'pdf_corrompido'::text, 'nome_corrompido_na_fonte'::text, 'video'::text, 'outra'::text]))),
    CONSTRAINT acervo_expurgo_etapa_check CHECK ((etapa = ANY (ARRAY['pdf'::text, 'texto'::text, 'questoes'::text])))
);

CREATE SEQUENCE diztudo.acervo_familia_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

CREATE TABLE diztudo.acervo_incidencia (
    banca text NOT NULL,
    concurso_id integer NOT NULL,
    ano smallint,
    disciplina text NOT NULL,
    assunto text DEFAULT ''::text NOT NULL,
    bloco text DEFAULT ''::text NOT NULL,
    questoes integer NOT NULL
);

CREATE TABLE diztudo.acervo_incidencia_cargo (
    banca text NOT NULL,
    concurso_id integer NOT NULL,
    cargo_chave text NOT NULL,
    cargo_nome text NOT NULL,
    ano smallint,
    disciplina text NOT NULL,
    assunto text DEFAULT ''::text NOT NULL,
    bloco text DEFAULT ''::text NOT NULL,
    questoes integer NOT NULL
);

CREATE TABLE diztudo.acervo_oficial_vistos (
    banca text NOT NULL,
    id_site text NOT NULL,
    motivo text NOT NULL,
    visto_em timestamp with time zone DEFAULT now() NOT NULL
);

CREATE TABLE diztudo.acervo_questoes (
    arquivo_id bigint NOT NULL,
    numero smallint NOT NULL,
    banca text NOT NULL,
    evento text NOT NULL,
    ano smallint,
    hash text NOT NULL,
    disciplina text,
    assunto text
);

CREATE TABLE diztudo.acervo_uso_ia (
    dia date NOT NULL,
    pedidos integer DEFAULT 0 NOT NULL,
    tokens_entrada bigint DEFAULT 0 NOT NULL,
    tokens_saida bigint DEFAULT 0 NOT NULL
);

CREATE TABLE diztudo.assunto_alias (
    alias_disciplina text NOT NULL,
    alias_codigo text NOT NULL,
    pai text,
    nome text NOT NULL,
    canonico_disciplina text NOT NULL,
    canonico_codigo text NOT NULL
);

CREATE TABLE diztudo.assunto_disciplina (
    disciplina text NOT NULL,
    assunto_disciplina text NOT NULL,
    assunto_codigo text NOT NULL
);

CREATE TABLE diztudo.assuntos (
    disciplina text NOT NULL,
    codigo text NOT NULL,
    nome text NOT NULL,
    pai text,
    ordem smallint,
    ativo boolean DEFAULT true NOT NULL,
    nivel smallint,
    elegivel boolean DEFAULT true NOT NULL,
    origem text
);

CREATE TABLE diztudo.autorizados (
    email text NOT NULL,
    criado_em timestamp with time zone DEFAULT now() NOT NULL
);

CREATE TABLE diztudo.backup_execucoes (
    id bigint NOT NULL,
    tarefa text NOT NULL,
    situacao text NOT NULL,
    detalhe jsonb,
    em timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT backup_execucoes_situacao_check CHECK ((situacao = ANY (ARRAY['ok'::text, 'parcial'::text, 'falhou'::text])))
);

CREATE SEQUENCE diztudo.backup_execucoes_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE diztudo.backup_execucoes_id_seq OWNED BY diztudo.backup_execucoes.id;

CREATE TABLE diztudo.cargos (
    id integer NOT NULL,
    evento_id integer NOT NULL,
    nome text NOT NULL,
    chave text NOT NULL,
    origem text NOT NULL,
    CONSTRAINT cargos_origem_check CHECK ((origem = ANY (ARRAY['catalogo'::text, 'edital'::text, 'caderno'::text])))
);

ALTER TABLE diztudo.cargos ALTER COLUMN id ADD GENERATED BY DEFAULT AS IDENTITY (
    SEQUENCE NAME diztudo.cargos_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);

CREATE TABLE diztudo.classificacoes_prontas (
    hash text NOT NULL,
    disciplina text NOT NULL,
    assunto text,
    fonte text NOT NULL,
    arquivo_id bigint,
    n smallint,
    criado_em timestamp with time zone DEFAULT now() NOT NULL
);

CREATE TABLE diztudo.concursos (
    id integer NOT NULL,
    banca text NOT NULL,
    orgao_id integer,
    ano smallint,
    nome text,
    chave text NOT NULL,
    data_prova date
);

ALTER TABLE diztudo.concursos ALTER COLUMN id ADD GENERATED BY DEFAULT AS IDENTITY (
    SEQUENCE NAME diztudo.concursos_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);

CREATE TABLE diztudo.disciplinas (
    codigo text NOT NULL,
    nome text NOT NULL,
    area text,
    apelidos text[] DEFAULT '{}'::text[] NOT NULL,
    ordem smallint,
    ativa boolean DEFAULT true NOT NULL
);

CREATE TABLE diztudo.documentos (
    id bigint NOT NULL,
    sha256 text NOT NULL,
    banca text NOT NULL,
    deposito smallint DEFAULT 1 NOT NULL,
    objeto text NOT NULL,
    bytes bigint,
    paginas integer,
    texto_armazenado boolean DEFAULT false NOT NULL,
    guardado_em timestamp with time zone DEFAULT now() NOT NULL
);

ALTER TABLE diztudo.documentos ALTER COLUMN id ADD GENERATED BY DEFAULT AS IDENTITY (
    SEQUENCE NAME diztudo.documentos_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);

CREATE TABLE diztudo.edital_blocos (
    id bigint NOT NULL,
    cargo_id bigint NOT NULL,
    bloco text,
    nome_original text,
    questoes smallint,
    ordem smallint NOT NULL,
    CONSTRAINT edital_blocos_bloco_check CHECK ((bloco = ANY (ARRAY['basicos'::text, 'especificos'::text, 'especializados'::text, 'complementares'::text])))
);

CREATE SEQUENCE diztudo.edital_blocos_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE diztudo.edital_blocos_id_seq OWNED BY diztudo.edital_blocos.id;

CREATE TABLE diztudo.edital_cargos (
    id bigint NOT NULL,
    arquivo_id bigint NOT NULL,
    cargo text NOT NULL,
    cargo_chave text NOT NULL,
    criado_em timestamp with time zone DEFAULT now() NOT NULL,
    atualizado_em timestamp with time zone DEFAULT now() NOT NULL,
    evento_id integer,
    cargo_id integer,
    concurso_id integer
);

CREATE SEQUENCE diztudo.edital_cargos_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE diztudo.edital_cargos_id_seq OWNED BY diztudo.edital_cargos.id;

CREATE TABLE diztudo.edital_conteudos (
    id bigint NOT NULL,
    bloco_id bigint NOT NULL,
    disciplina text,
    nome_original text NOT NULL,
    questoes smallint,
    topicos jsonb DEFAULT '[]'::jsonb NOT NULL,
    ordem smallint NOT NULL
);

CREATE SEQUENCE diztudo.edital_conteudos_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE diztudo.edital_conteudos_id_seq OWNED BY diztudo.edital_conteudos.id;

CREATE TABLE diztudo.edital_datas (
    arquivo_id bigint NOT NULL,
    data_prova date,
    erro text,
    lido_em timestamp with time zone DEFAULT now() NOT NULL
);

CREATE TABLE diztudo.edital_estruturas_lotes (
    objeto text NOT NULL,
    banca text NOT NULL,
    deposito smallint DEFAULT 1 NOT NULL,
    sha256 text NOT NULL,
    editais integer,
    fonte text NOT NULL,
    criado_em timestamp with time zone DEFAULT now() NOT NULL,
    aplicado_em timestamp with time zone,
    erro text
);

CREATE TABLE diztudo.edital_estruturas_partes (
    arquivo_id bigint NOT NULL,
    parte smallint NOT NULL,
    total smallint NOT NULL,
    texto text NOT NULL,
    criado_em timestamp with time zone DEFAULT now() NOT NULL
);

CREATE TABLE diztudo.edital_estruturas_prontas (
    arquivo_id bigint NOT NULL,
    estrutura jsonb NOT NULL,
    fonte text NOT NULL,
    criado_em timestamp with time zone DEFAULT now() NOT NULL,
    aplicada_em timestamp with time zone,
    erro text
);

CREATE TABLE diztudo.edital_extracoes (
    arquivo_id bigint NOT NULL,
    situacao text NOT NULL,
    tentativas smallint DEFAULT 1 NOT NULL,
    cargos smallint,
    data_prova date,
    erro text,
    em timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT edital_extracoes_situacao_check CHECK ((situacao = ANY (ARRAY['ok'::text, 'sem_estrutura'::text, 'falhou'::text])))
);

CREATE TABLE diztudo.edital_topico_assuntos (
    topico_id bigint NOT NULL,
    disciplina text NOT NULL,
    assunto text,
    ativo boolean DEFAULT true NOT NULL,
    CONSTRAINT edital_topico_assuntos_assunto_check CHECK ((assunto <> ''::text))
);

CREATE TABLE diztudo.edital_topicos (
    id bigint NOT NULL,
    conteudo_id bigint NOT NULL,
    ordem smallint NOT NULL,
    texto text NOT NULL,
    disciplina text,
    assunto text
);

CREATE SEQUENCE diztudo.edital_topicos_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE diztudo.edital_topicos_id_seq OWNED BY diztudo.edital_topicos.id;

CREATE VIEW diztudo.edital_topicos_resumo AS
 SELECT t.id AS topico_id,
    t.conteudo_id,
        CASE
            WHEN (v.topico_id IS NOT NULL) THEN v.disciplina
            ELSE COALESCE(t.disciplina, c.disciplina, ''::text)
        END AS disciplina,
    COALESCE(
        CASE
            WHEN (v.topico_id IS NOT NULL) THEN v.assunto
            ELSE t.assunto
        END, ''::text) AS assunto
   FROM ((diztudo.edital_topicos t
     JOIN diztudo.edital_conteudos c ON ((c.id = t.conteudo_id)))
     LEFT JOIN diztudo.edital_topico_assuntos v ON (((v.topico_id = t.id) AND v.ativo)));

CREATE TABLE diztudo.estado_usuario (
    usuario_id uuid NOT NULL,
    dados jsonb DEFAULT '{}'::jsonb NOT NULL,
    provas jsonb DEFAULT '[]'::jsonb NOT NULL,
    versao integer DEFAULT 0 NOT NULL,
    atualizado_em timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT estado_usuario_dados_check CHECK ((jsonb_typeof(dados) = 'object'::text)),
    CONSTRAINT estado_usuario_provas_check CHECK ((jsonb_typeof(provas) = 'array'::text))
);

CREATE TABLE diztudo.familia_concursos (
    familia bigint NOT NULL,
    evento_id integer NOT NULL,
    ano smallint,
    concurso_id integer
);

CREATE TABLE diztudo.familias (
    id bigint NOT NULL,
    banca text NOT NULL,
    disciplina text NOT NULL,
    assunto text,
    concursos integer DEFAULT 0 NOT NULL,
    rep_base text,
    rep_id bigint,
    rep_ano smallint,
    atualizado_em timestamp with time zone DEFAULT now() NOT NULL
);

CREATE TABLE diztudo.fila_pdf (
    arquivo_id bigint NOT NULL,
    situacao text NOT NULL,
    tentativas smallint DEFAULT 0 NOT NULL,
    erro text,
    atualizado_em timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT fila_pdf_situacao_check CHECK ((situacao = ANY (ARRAY['pendente'::text, 'guardado'::text, 'falhou'::text, 'sem_espaco'::text])))
);

CREATE TABLE diztudo.fila_questoes (
    arquivo_id bigint NOT NULL,
    situacao text NOT NULL,
    tentativas smallint DEFAULT 0 NOT NULL,
    questoes smallint,
    base text,
    gabarito_tentado_em timestamp with time zone,
    atualizado_em timestamp with time zone DEFAULT now() NOT NULL,
    formato text,
    nivel text,
    problemas text[] DEFAULT '{}'::text[] NOT NULL,
    com_gabarito smallint,
    separado_em timestamp with time zone,
    CONSTRAINT fila_questoes_formato_check CHECK ((formato = ANY (ARRAY['certo_errado'::text, 'multipla'::text, 'misto'::text]))),
    CONSTRAINT fila_questoes_nivel_check CHECK ((nivel = ANY (ARRAY['fundamental'::text, 'medio'::text, 'superior'::text]))),
    CONSTRAINT fila_questoes_situacao_check CHECK ((situacao = ANY (ARRAY['pendente'::text, 'separado'::text, 'revisar'::text, 'sem_questoes'::text, 'carregado'::text, 'classificado'::text, 'falhou'::text])))
);

CREATE TABLE diztudo.fila_texto (
    arquivo_id bigint NOT NULL,
    situacao text NOT NULL,
    tentativas smallint DEFAULT 0 NOT NULL,
    erro text,
    extraido_em timestamp with time zone,
    atualizado_em timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT fila_texto_situacao_check CHECK ((situacao = ANY (ARRAY['pendente'::text, 'extraido'::text, 'falhou'::text])))
);

CREATE TABLE diztudo.ia_uso (
    usuario_id uuid NOT NULL,
    dia date NOT NULL,
    chamadas integer DEFAULT 0 NOT NULL,
    tokens_entrada bigint DEFAULT 0 NOT NULL,
    tokens_saida bigint DEFAULT 0 NOT NULL
);

CREATE MATERIALIZED VIEW diztudo.mv_edital_assuntos AS
 SELECT a.banca,
    t.disciplina,
    t.assunto,
    (count(DISTINCT t.topico_id))::integer AS topicos,
    (count(DISTINCT ec.arquivo_id))::integer AS editais,
    (count(DISTINCT ec.concurso_id))::integer AS concursos,
    (count(DISTINCT ec.id))::integer AS cargos
   FROM ((((diztudo.edital_topicos_resumo t
     JOIN diztudo.edital_conteudos c ON ((c.id = t.conteudo_id)))
     JOIN diztudo.edital_blocos b ON ((b.id = c.bloco_id)))
     JOIN diztudo.edital_cargos ec ON ((ec.id = b.cargo_id)))
     JOIN diztudo.acervo_arquivos a ON ((a.id = ec.arquivo_id)))
  GROUP BY a.banca, t.disciplina, t.assunto
  WITH NO DATA;

CREATE MATERIALIZED VIEW diztudo.mv_edital_assuntos_028 AS
 SELECT a.banca,
    COALESCE(c.disciplina, ''::text) AS disciplina,
    COALESCE(t.assunto, ''::text) AS assunto,
    (count(*))::integer AS topicos,
    (count(DISTINCT ec.arquivo_id))::integer AS editais,
    (count(DISTINCT ec.concurso_id))::integer AS concursos,
    (count(DISTINCT ec.id))::integer AS cargos
   FROM ((((diztudo.edital_topicos t
     JOIN diztudo.edital_conteudos c ON ((c.id = t.conteudo_id)))
     JOIN diztudo.edital_blocos b ON ((b.id = c.bloco_id)))
     JOIN diztudo.edital_cargos ec ON ((ec.id = b.cargo_id)))
     JOIN diztudo.acervo_arquivos a ON ((a.id = ec.arquivo_id)))
  GROUP BY a.banca, COALESCE(c.disciplina, ''::text), COALESCE(t.assunto, ''::text)
  WITH NO DATA;

CREATE MATERIALIZED VIEW diztudo.mv_edital_disciplinas AS
 WITH disciplinas_conteudo AS (
         SELECT DISTINCT edital_topicos_resumo.conteudo_id,
            edital_topicos_resumo.disciplina
           FROM diztudo.edital_topicos_resumo
        UNION
         SELECT c_1.id,
            COALESCE(c_1.disciplina, ''::text) AS "coalesce"
           FROM diztudo.edital_conteudos c_1
          WHERE (NOT (EXISTS ( SELECT
                   FROM diztudo.edital_topicos t
                  WHERE (t.conteudo_id = c_1.id))))
        )
 SELECT a.banca,
    d.disciplina,
    COALESCE(b.bloco, ''::text) AS bloco,
    (count(DISTINCT ec.arquivo_id))::integer AS editais,
    (count(DISTINCT ec.concurso_id))::integer AS concursos,
    (count(DISTINCT ec.id))::integer AS cargos,
    round(avg(c.questoes) FILTER (WHERE (c.disciplina = d.disciplina)), 1) AS questoes_media,
    min(e.ano) AS de,
    max(e.ano) AS ate
   FROM (((((disciplinas_conteudo d
     JOIN diztudo.edital_conteudos c ON ((c.id = d.conteudo_id)))
     JOIN diztudo.edital_blocos b ON ((b.id = c.bloco_id)))
     JOIN diztudo.edital_cargos ec ON ((ec.id = b.cargo_id)))
     JOIN diztudo.acervo_arquivos a ON ((a.id = ec.arquivo_id)))
     LEFT JOIN diztudo.acervo_eventos e ON ((e.id = ec.evento_id)))
  GROUP BY a.banca, d.disciplina, COALESCE(b.bloco, ''::text)
  WITH NO DATA;

CREATE MATERIALIZED VIEW diztudo.mv_edital_disciplinas_028 AS
 SELECT a.banca,
    COALESCE(c.disciplina, ''::text) AS disciplina,
    COALESCE(b.bloco, ''::text) AS bloco,
    (count(DISTINCT ec.arquivo_id))::integer AS editais,
    (count(DISTINCT ec.concurso_id))::integer AS concursos,
    (count(DISTINCT ec.id))::integer AS cargos,
    round(avg(c.questoes), 1) AS questoes_media,
    min(e.ano) AS de,
    max(e.ano) AS ate
   FROM ((((diztudo.edital_cargos ec
     JOIN diztudo.edital_blocos b ON ((b.cargo_id = ec.id)))
     JOIN diztudo.edital_conteudos c ON ((c.bloco_id = b.id)))
     JOIN diztudo.acervo_arquivos a ON ((a.id = ec.arquivo_id)))
     LEFT JOIN diztudo.acervo_eventos e ON (((e.banca = a.banca) AND (e.codigo = a.evento))))
  GROUP BY a.banca, COALESCE(c.disciplina, ''::text), COALESCE(b.bloco, ''::text)
  WITH NO DATA;

CREATE MATERIALIZED VIEW diztudo.mv_incidencia_ano AS
 SELECT banca,
    ano,
    disciplina,
    assunto,
    bloco,
    (sum(questoes))::integer AS questoes,
    (count(DISTINCT concurso_id))::integer AS concursos
   FROM diztudo.acervo_incidencia
  GROUP BY banca, ano, disciplina, assunto, bloco
  WITH NO DATA;

CREATE MATERIALIZED VIEW diztudo.mv_incidencia_cargo AS
 SELECT cargo_chave,
    banca,
    disciplina,
    assunto,
    bloco,
    mode() WITHIN GROUP (ORDER BY acervo_incidencia_cargo.cargo_nome) AS cargo_nome,
    (sum(questoes))::integer AS questoes,
    (count(DISTINCT concurso_id))::integer AS concursos,
    min(ano) AS de,
    max(ano) AS ate
   FROM diztudo.acervo_incidencia_cargo
  GROUP BY cargo_chave, banca, disciplina, assunto, bloco
  WITH NO DATA;

CREATE MATERIALIZED VIEW diztudo.mv_incidencia_orgao AS
 SELECT COALESCE(k.orgao_id, 0) AS orgao_id,
    i.banca,
    i.disciplina,
    i.assunto,
    i.bloco,
    (sum(i.questoes))::integer AS questoes,
    (count(DISTINCT i.concurso_id))::integer AS concursos,
    min(i.ano) AS de,
    max(i.ano) AS ate
   FROM (diztudo.acervo_incidencia i
     JOIN diztudo.concursos k ON ((k.id = i.concurso_id)))
  GROUP BY COALESCE(k.orgao_id, 0), i.banca, i.disciplina, i.assunto, i.bloco
  WITH NO DATA;

CREATE TABLE diztudo.oauth_estados (
    estado_hash text NOT NULL,
    verificador text NOT NULL,
    volta text NOT NULL,
    expira_em timestamp with time zone NOT NULL
);

CREATE TABLE diztudo.operarios (
    id text NOT NULL,
    banca text NOT NULL,
    onde text NOT NULL,
    visto_em timestamp with time zone DEFAULT now() NOT NULL,
    ultimo jsonb
);

CREATE TABLE diztudo.orgao_apelidos (
    apelido text NOT NULL,
    orgao_id integer NOT NULL,
    origem text NOT NULL,
    CONSTRAINT orgao_apelidos_origem_check CHECK ((origem = ANY (ARRAY['nome'::text, 'sigla'::text, 'gerada'::text, 'manual'::text])))
);

CREATE TABLE diztudo.orgaos (
    id integer NOT NULL,
    nome text NOT NULL,
    sigla text,
    uf text,
    chave text NOT NULL
);

ALTER TABLE diztudo.orgaos ALTER COLUMN id ADD GENERATED BY DEFAULT AS IDENTITY (
    SEQUENCE NAME diztudo.orgaos_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1
);

CREATE TABLE diztudo.questoes_bases (
    id text NOT NULL,
    bancas text[] NOT NULL,
    papel text NOT NULL,
    janela_anos smallint,
    ano_inicio smallint,
    ano_fim smallint,
    situacao text DEFAULT 'ativa'::text NOT NULL,
    projeto text,
    descricao text,
    tamanho_mb integer,
    medido_em timestamp with time zone,
    CONSTRAINT questoes_bases_papel_check CHECK ((papel = ANY (ARRAY['principal'::text, 'auxiliar'::text, 'unica'::text]))),
    CONSTRAINT questoes_bases_situacao_check CHECK ((situacao = ANY (ARRAY['ativa'::text, 'somente_leitura'::text, 'cheia'::text])))
);

CREATE TABLE diztudo.questoes_expurgo (
    id bigint NOT NULL,
    etapa text NOT NULL,
    motivo text NOT NULL,
    banca text NOT NULL,
    evento text,
    concurso_id bigint,
    arquivo_id bigint NOT NULL,
    numero smallint,
    hash text,
    base text,
    detalhe jsonb DEFAULT '{}'::jsonb NOT NULL,
    situacao text DEFAULT 'pendente'::text NOT NULL,
    observacao text,
    registrado_em timestamp with time zone DEFAULT now() NOT NULL,
    atualizado_em timestamp with time zone DEFAULT now() NOT NULL,
    tratado_em timestamp with time zone,
    CONSTRAINT questoes_expurgo_etapa_check CHECK ((etapa = ANY (ARRAY['separacao'::text, 'quarentena'::text, 'recarga'::text, 'classificacao'::text, 'gabarito'::text, 'edital'::text]))),
    CONSTRAINT questoes_expurgo_situacao_check CHECK ((situacao = ANY (ARRAY['pendente'::text, 'tratado'::text, 'descartado'::text])))
);

CREATE SEQUENCE diztudo.questoes_expurgo_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE diztudo.questoes_expurgo_id_seq OWNED BY diztudo.questoes_expurgo.id;

CREATE TABLE diztudo.recarga_questoes (
    arquivo_id bigint NOT NULL,
    base text NOT NULL,
    concurso_id bigint NOT NULL,
    motivo text NOT NULL,
    situacao text DEFAULT 'pendente'::text NOT NULL,
    detalhe jsonb DEFAULT '{}'::jsonb NOT NULL,
    criado_em timestamp with time zone DEFAULT now() NOT NULL,
    feito_em timestamp with time zone,
    CONSTRAINT recarga_questoes_situacao_check CHECK ((situacao = ANY (ARRAY['pendente'::text, 'feito'::text, 'falhou'::text])))
);

CREATE TABLE diztudo.servidor_logs (
    nome text NOT NULL,
    conteudo text NOT NULL,
    bytes bigint,
    modificado_em timestamp with time zone,
    atualizado_em timestamp with time zone DEFAULT now() NOT NULL
);

CREATE TABLE diztudo.sessoes (
    token_hash text NOT NULL,
    usuario_id uuid NOT NULL,
    criada_em timestamp with time zone DEFAULT now() NOT NULL,
    expira_em timestamp with time zone NOT NULL,
    ip text,
    agente text,
    token_registro text
);

CREATE TABLE diztudo.tax_prep_catalogo (
    disciplina text NOT NULL,
    codigo text NOT NULL,
    nome text NOT NULL,
    pai text,
    nivel smallint,
    papel text,
    elegivel boolean,
    origem text,
    observacao text,
    situacao text DEFAULT 'candidato'::text NOT NULL,
    atualizado_em timestamp with time zone DEFAULT now() NOT NULL,
    canonico text,
    CONSTRAINT tax_prep_catalogo_situacao_check CHECK ((situacao = ANY (ARRAY['vigente'::text, 'candidato'::text, 'homologado'::text, 'descartado'::text])))
);

CREATE TABLE diztudo.tax_prep_pares (
    id bigint NOT NULL,
    rotulo text NOT NULL,
    texto text NOT NULL,
    ocorrencias integer DEFAULT 0 NOT NULL,
    origem text NOT NULL,
    fonte text,
    parecer text,
    chaves text[] DEFAULT '{}'::text[] NOT NULL,
    conceitos text,
    justificativa text,
    situacao text DEFAULT 'pendente'::text NOT NULL,
    etapa smallint,
    homologado_em timestamp with time zone,
    revisor text,
    revisado_em timestamp with time zone,
    observacao text,
    CONSTRAINT tax_prep_pares_origem_check CHECK ((origem = ANY (ARRAY['incremental'::text, 'exato'::text, 'grupo_texto'::text, 'novo'::text]))),
    CONSTRAINT tax_prep_pares_situacao_check CHECK ((situacao = ANY (ARRAY['pendente'::text, 'proposto'::text, 'confirmado'::text, 'ajustar'::text, 'lacuna'::text, 'fora_de_escopo'::text])))
);

CREATE VIEW diztudo.tax_chaves_carga AS
 WITH resolvidas AS (
         SELECT p.id,
            COALESCE(c.canonico, k.chave) AS chave,
            k.ordem
           FROM ((diztudo.tax_prep_pares p
             CROSS JOIN LATERAL unnest(p.chaves) WITH ORDINALITY k(chave, ordem))
             LEFT JOIN diztudo.tax_prep_catalogo c ON (((((c.disciplina || ':'::text) || c.codigo) = k.chave) AND (c.papel = 'Alias'::text))))
          WHERE ((p.situacao = 'confirmado'::text) AND (p.homologado_em IS NOT NULL))
        )
 SELECT id,
    split_part(chave, ':'::text, 1) AS disciplina,
    NULLIF(split_part(chave, ':'::text, 2), split_part(chave, ':'::text, 1)) AS assunto,
    min(ordem) AS ordem,
    count(*) AS multiplicidade
   FROM resolvidas
  GROUP BY id, chave;

CREATE TABLE diztudo.tax_pares_publicados (
    par_id bigint NOT NULL,
    chaves jsonb NOT NULL
);

CREATE VIEW diztudo.tax_chaves_publicadas AS
 SELECT p.rotulo,
    p.texto,
    k.disciplina,
    k.assunto,
    k.ordem
   FROM ((diztudo.tax_pares_publicados v
     JOIN diztudo.tax_prep_pares p ON ((p.id = v.par_id)))
     CROSS JOIN LATERAL jsonb_to_recordset(v.chaves) k(disciplina text, assunto text, ordem bigint));

CREATE VIEW diztudo.tax_prep_canonicos AS
 SELECT ((c.disciplina || ':'::text) || c.codigo) AS canonico,
    c.nome,
    array_agg(DISTINCT d.disciplina ORDER BY d.disciplina) AS disciplinas,
    array_agg(DISTINCT ((a.disciplina || ':'::text) || a.codigo)) FILTER (WHERE (a.codigo IS NOT NULL)) AS aliases
   FROM ((diztudo.tax_prep_catalogo c
     LEFT JOIN diztudo.tax_prep_catalogo a ON ((a.canonico = ((c.disciplina || ':'::text) || c.codigo))))
     CROSS JOIN LATERAL ( SELECT c.disciplina
        UNION
         SELECT a.disciplina
          WHERE (a.disciplina IS NOT NULL)) d(disciplina))
  WHERE (c.canonico IS NULL)
  GROUP BY ((c.disciplina || ':'::text) || c.codigo), c.nome
 HAVING (count(a.codigo) > 0);

CREATE TABLE diztudo.tax_prep_cargas (
    arquivo text NOT NULL,
    carregado_em timestamp with time zone DEFAULT now() NOT NULL,
    resumo jsonb
);

CREATE TABLE diztudo.tax_prep_disciplinas (
    codigo text NOT NULL,
    nome text NOT NULL,
    area text,
    uso text,
    origem text,
    situacao text DEFAULT 'candidata'::text NOT NULL,
    atualizado_em timestamp with time zone DEFAULT now() NOT NULL,
    CONSTRAINT tax_prep_disciplinas_situacao_check CHECK ((situacao = ANY (ARRAY['vigente'::text, 'candidata'::text, 'homologada'::text, 'descartada'::text])))
);

CREATE VIEW diztudo.tax_prep_chaves_orfas AS
 SELECT p.id,
    p.rotulo,
    p.texto,
    k.chave
   FROM (diztudo.tax_prep_pares p
     CROSS JOIN LATERAL unnest(p.chaves) k(chave))
  WHERE ((NOT (EXISTS ( SELECT 1
           FROM diztudo.tax_prep_catalogo c
          WHERE (((c.disciplina || ':'::text) || c.codigo) = k.chave)))) AND (NOT (EXISTS ( SELECT 1
           FROM diztudo.tax_prep_disciplinas d
          WHERE ((d.codigo = split_part(k.chave, ':'::text, 1)) AND (split_part(k.chave, ':'::text, 2) = d.codigo))))));

CREATE VIEW diztudo.tax_prep_cobertura AS
 SELECT origem,
    situacao,
    count(*) AS pares,
    sum(ocorrencias) AS ocorrencias,
    round(((100.0 * (sum(ocorrencias))::numeric) / NULLIF(sum(sum(ocorrencias)) OVER (), (0)::numeric)), 2) AS pct_ocorrencias
   FROM diztudo.tax_prep_pares
  GROUP BY origem, situacao;

CREATE TABLE diztudo.tax_prep_historico (
    id bigint NOT NULL,
    par_id bigint NOT NULL,
    antes jsonb,
    depois jsonb,
    revisor text,
    em timestamp with time zone DEFAULT now() NOT NULL
);

CREATE SEQUENCE diztudo.tax_prep_historico_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE diztudo.tax_prep_historico_id_seq OWNED BY diztudo.tax_prep_historico.id;

CREATE SEQUENCE diztudo.tax_prep_pares_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE diztudo.tax_prep_pares_id_seq OWNED BY diztudo.tax_prep_pares.id;

CREATE TABLE diztudo.usuarios (
    id uuid DEFAULT gen_random_uuid() NOT NULL,
    email text NOT NULL,
    nome text,
    foto text,
    google_sub text,
    criado_em timestamp with time zone DEFAULT now() NOT NULL,
    ultimo_acesso timestamp with time zone,
    CONSTRAINT usuarios_email_check CHECK ((email = lower(email)))
);

ALTER TABLE ONLY diztudo.acervo_arquivos ALTER COLUMN id SET DEFAULT nextval('diztudo.acervo_arquivos_id_seq'::regclass);

ALTER TABLE ONLY diztudo.acervo_bases ALTER COLUMN id SET DEFAULT nextval('diztudo.acervo_bases_id_seq'::regclass);

ALTER TABLE ONLY diztudo.backup_execucoes ALTER COLUMN id SET DEFAULT nextval('diztudo.backup_execucoes_id_seq'::regclass);

ALTER TABLE ONLY diztudo.edital_blocos ALTER COLUMN id SET DEFAULT nextval('diztudo.edital_blocos_id_seq'::regclass);

ALTER TABLE ONLY diztudo.edital_cargos ALTER COLUMN id SET DEFAULT nextval('diztudo.edital_cargos_id_seq'::regclass);

ALTER TABLE ONLY diztudo.edital_conteudos ALTER COLUMN id SET DEFAULT nextval('diztudo.edital_conteudos_id_seq'::regclass);

ALTER TABLE ONLY diztudo.edital_topicos ALTER COLUMN id SET DEFAULT nextval('diztudo.edital_topicos_id_seq'::regclass);

ALTER TABLE ONLY diztudo.questoes_expurgo ALTER COLUMN id SET DEFAULT nextval('diztudo.questoes_expurgo_id_seq'::regclass);

ALTER TABLE ONLY diztudo.tax_prep_historico ALTER COLUMN id SET DEFAULT nextval('diztudo.tax_prep_historico_id_seq'::regclass);

ALTER TABLE ONLY diztudo.tax_prep_pares ALTER COLUMN id SET DEFAULT nextval('diztudo.tax_prep_pares_id_seq'::regclass);

ALTER TABLE ONLY diztudo.acervo_armazenamentos
    ADD CONSTRAINT acervo_armazenamentos_pkey PRIMARY KEY (banca, ordem);

ALTER TABLE ONLY diztudo.acervo_arquivos
    ADD CONSTRAINT acervo_arquivos_banca_evento_nome_arquivo_key UNIQUE (banca, evento, nome_arquivo);

ALTER TABLE ONLY diztudo.acervo_arquivos
    ADD CONSTRAINT acervo_arquivos_pkey PRIMARY KEY (id);

ALTER TABLE ONLY diztudo.acervo_backups
    ADD CONSTRAINT acervo_backups_pkey PRIMARY KEY (arquivo_id, destino);

ALTER TABLE ONLY diztudo.acervo_bases
    ADD CONSTRAINT acervo_bases_hash_key UNIQUE (hash);

ALTER TABLE ONLY diztudo.acervo_bases
    ADD CONSTRAINT acervo_bases_pkey PRIMARY KEY (id);

ALTER TABLE ONLY diztudo.acervo_eventos
    ADD CONSTRAINT acervo_eventos_pkey PRIMARY KEY (banca, codigo);

ALTER TABLE ONLY diztudo.acervo_expurgo
    ADD CONSTRAINT acervo_expurgo_pkey PRIMARY KEY (arquivo_id, etapa);

ALTER TABLE ONLY diztudo.acervo_incidencia_cargo
    ADD CONSTRAINT acervo_incidencia_cargo_pkey PRIMARY KEY (banca, concurso_id, cargo_chave, disciplina, assunto, bloco);

ALTER TABLE ONLY diztudo.acervo_incidencia
    ADD CONSTRAINT acervo_incidencia_pkey PRIMARY KEY (banca, concurso_id, disciplina, assunto, bloco);

ALTER TABLE ONLY diztudo.acervo_oficial_vistos
    ADD CONSTRAINT acervo_oficial_vistos_pkey PRIMARY KEY (banca, id_site);

ALTER TABLE ONLY diztudo.acervo_questoes
    ADD CONSTRAINT acervo_questoes_pkey PRIMARY KEY (arquivo_id, numero);

ALTER TABLE ONLY diztudo.acervo_uso_ia
    ADD CONSTRAINT acervo_uso_ia_pkey PRIMARY KEY (dia);

ALTER TABLE ONLY diztudo.assunto_alias
    ADD CONSTRAINT assunto_alias_pkey PRIMARY KEY (alias_disciplina, alias_codigo);

ALTER TABLE ONLY diztudo.assunto_disciplina
    ADD CONSTRAINT assunto_disciplina_pkey PRIMARY KEY (disciplina, assunto_disciplina, assunto_codigo);

ALTER TABLE ONLY diztudo.assuntos
    ADD CONSTRAINT assuntos_pkey PRIMARY KEY (disciplina, codigo);

ALTER TABLE ONLY diztudo.autorizados
    ADD CONSTRAINT autorizados_pkey PRIMARY KEY (email);

ALTER TABLE ONLY diztudo.backup_execucoes
    ADD CONSTRAINT backup_execucoes_pkey PRIMARY KEY (id);

ALTER TABLE ONLY diztudo.cargos
    ADD CONSTRAINT cargos_evento_id_chave_key UNIQUE (evento_id, chave);

ALTER TABLE ONLY diztudo.cargos
    ADD CONSTRAINT cargos_pkey PRIMARY KEY (id);

ALTER TABLE ONLY diztudo.classificacoes_prontas
    ADD CONSTRAINT classificacoes_prontas_pkey PRIMARY KEY (hash);

ALTER TABLE ONLY diztudo.concursos
    ADD CONSTRAINT concursos_banca_chave_key UNIQUE (banca, chave);

ALTER TABLE ONLY diztudo.concursos
    ADD CONSTRAINT concursos_pkey PRIMARY KEY (id);

ALTER TABLE ONLY diztudo.disciplinas
    ADD CONSTRAINT disciplinas_pkey PRIMARY KEY (codigo);

ALTER TABLE ONLY diztudo.documentos
    ADD CONSTRAINT documentos_pkey PRIMARY KEY (id);

ALTER TABLE ONLY diztudo.documentos
    ADD CONSTRAINT documentos_sha256_key UNIQUE (sha256);

ALTER TABLE ONLY diztudo.edital_blocos
    ADD CONSTRAINT edital_blocos_pkey PRIMARY KEY (id);

ALTER TABLE ONLY diztudo.edital_cargos
    ADD CONSTRAINT edital_cargos_arquivo_id_cargo_chave_key UNIQUE (arquivo_id, cargo_chave);

ALTER TABLE ONLY diztudo.edital_cargos
    ADD CONSTRAINT edital_cargos_pkey PRIMARY KEY (id);

ALTER TABLE ONLY diztudo.edital_conteudos
    ADD CONSTRAINT edital_conteudos_pkey PRIMARY KEY (id);

ALTER TABLE ONLY diztudo.edital_datas
    ADD CONSTRAINT edital_datas_pkey PRIMARY KEY (arquivo_id);

ALTER TABLE ONLY diztudo.edital_estruturas_lotes
    ADD CONSTRAINT edital_estruturas_lotes_pkey PRIMARY KEY (objeto);

ALTER TABLE ONLY diztudo.edital_estruturas_partes
    ADD CONSTRAINT edital_estruturas_partes_pkey PRIMARY KEY (arquivo_id, parte);

ALTER TABLE ONLY diztudo.edital_estruturas_prontas
    ADD CONSTRAINT edital_estruturas_prontas_pkey PRIMARY KEY (arquivo_id);

ALTER TABLE ONLY diztudo.edital_extracoes
    ADD CONSTRAINT edital_extracoes_pkey PRIMARY KEY (arquivo_id);

ALTER TABLE ONLY diztudo.edital_topicos
    ADD CONSTRAINT edital_topicos_conteudo_id_ordem_key UNIQUE (conteudo_id, ordem);

ALTER TABLE ONLY diztudo.edital_topicos
    ADD CONSTRAINT edital_topicos_pkey PRIMARY KEY (id);

ALTER TABLE ONLY diztudo.estado_usuario
    ADD CONSTRAINT estado_usuario_pkey PRIMARY KEY (usuario_id);

ALTER TABLE ONLY diztudo.familia_concursos
    ADD CONSTRAINT familia_concursos_pkey PRIMARY KEY (familia, evento_id);

ALTER TABLE ONLY diztudo.familias
    ADD CONSTRAINT familias_pkey PRIMARY KEY (id);

ALTER TABLE ONLY diztudo.fila_pdf
    ADD CONSTRAINT fila_pdf_pkey PRIMARY KEY (arquivo_id);

ALTER TABLE ONLY diztudo.fila_questoes
    ADD CONSTRAINT fila_questoes_pkey PRIMARY KEY (arquivo_id);

ALTER TABLE ONLY diztudo.fila_texto
    ADD CONSTRAINT fila_texto_pkey PRIMARY KEY (arquivo_id);

ALTER TABLE ONLY diztudo.ia_uso
    ADD CONSTRAINT ia_uso_pkey PRIMARY KEY (usuario_id, dia);

ALTER TABLE ONLY diztudo.oauth_estados
    ADD CONSTRAINT oauth_estados_pkey PRIMARY KEY (estado_hash);

ALTER TABLE ONLY diztudo.operarios
    ADD CONSTRAINT operarios_pkey PRIMARY KEY (id);

ALTER TABLE ONLY diztudo.orgao_apelidos
    ADD CONSTRAINT orgao_apelidos_pkey PRIMARY KEY (apelido);

ALTER TABLE ONLY diztudo.orgaos
    ADD CONSTRAINT orgaos_chave_key UNIQUE (chave);

ALTER TABLE ONLY diztudo.orgaos
    ADD CONSTRAINT orgaos_pkey PRIMARY KEY (id);

ALTER TABLE ONLY diztudo.questoes_bases
    ADD CONSTRAINT questoes_bases_pkey PRIMARY KEY (id);

ALTER TABLE ONLY diztudo.questoes_expurgo
    ADD CONSTRAINT questoes_expurgo_pkey PRIMARY KEY (id);

ALTER TABLE ONLY diztudo.recarga_questoes
    ADD CONSTRAINT recarga_questoes_pkey PRIMARY KEY (arquivo_id);

ALTER TABLE ONLY diztudo.servidor_logs
    ADD CONSTRAINT servidor_logs_pkey PRIMARY KEY (nome);

ALTER TABLE ONLY diztudo.sessoes
    ADD CONSTRAINT sessoes_pkey PRIMARY KEY (token_hash);

ALTER TABLE ONLY diztudo.tax_pares_publicados
    ADD CONSTRAINT tax_pares_publicados_pkey PRIMARY KEY (par_id);

ALTER TABLE ONLY diztudo.tax_prep_cargas
    ADD CONSTRAINT tax_prep_cargas_pkey PRIMARY KEY (arquivo);

ALTER TABLE ONLY diztudo.tax_prep_catalogo
    ADD CONSTRAINT tax_prep_catalogo_pkey PRIMARY KEY (disciplina, codigo);

ALTER TABLE ONLY diztudo.tax_prep_disciplinas
    ADD CONSTRAINT tax_prep_disciplinas_pkey PRIMARY KEY (codigo);

ALTER TABLE ONLY diztudo.tax_prep_historico
    ADD CONSTRAINT tax_prep_historico_pkey PRIMARY KEY (id);

ALTER TABLE ONLY diztudo.tax_prep_pares
    ADD CONSTRAINT tax_prep_pares_pkey PRIMARY KEY (id);

ALTER TABLE ONLY diztudo.tax_prep_pares
    ADD CONSTRAINT tax_prep_pares_rotulo_texto_key UNIQUE (rotulo, texto);

ALTER TABLE ONLY diztudo.usuarios
    ADD CONSTRAINT usuarios_email_key UNIQUE (email);

ALTER TABLE ONLY diztudo.usuarios
    ADD CONSTRAINT usuarios_pkey PRIMARY KEY (id);

CREATE INDEX acervo_arquivos_documento ON diztudo.acervo_arquivos USING btree (documento_id);

CREATE INDEX acervo_arquivos_fila ON diztudo.acervo_arquivos USING btree (status, tipo) WHERE (status = 'pendente'::text);

CREATE UNIQUE INDEX acervo_arquivos_pacote_parte ON diztudo.acervo_arquivos USING btree (pacote_id, pacote_ordem) WHERE (pacote_id IS NOT NULL);

CREATE INDEX acervo_arquivos_pdf ON diztudo.acervo_arquivos USING btree (pdf_status) WHERE (pdf_status = 'pendente'::text);

CREATE INDEX acervo_arquivos_url ON diztudo.acervo_arquivos USING btree (url);

CREATE UNIQUE INDEX acervo_backups_caminho ON diztudo.acervo_backups USING btree (destino, lower(caminho));

CREATE INDEX acervo_eventos_concurso ON diztudo.acervo_eventos USING btree (concurso_id);

CREATE UNIQUE INDEX acervo_eventos_id ON diztudo.acervo_eventos USING btree (id);

CREATE INDEX acervo_eventos_ler_orgao ON diztudo.acervo_eventos USING btree (id) WHERE (orgao_lido_em IS NULL);

CREATE INDEX acervo_eventos_orgao ON diztudo.acervo_eventos USING btree (orgao_id);

CREATE INDEX acervo_expurgo_banca ON diztudo.acervo_expurgo USING btree (banca, causa);

CREATE INDEX acervo_incidencia_banca_ano ON diztudo.acervo_incidencia USING btree (banca, ano);

CREATE INDEX acervo_incidencia_cargo_chave ON diztudo.acervo_incidencia_cargo USING btree (cargo_chave);

CREATE INDEX acervo_questoes_banca_ano ON diztudo.acervo_questoes USING btree (banca, ano);

CREATE INDEX acervo_questoes_hash ON diztudo.acervo_questoes USING btree (banca, evento, hash);

CREATE INDEX backup_execucoes_em ON diztudo.backup_execucoes USING btree (em DESC);

CREATE INDEX classificacoes_prontas_arquivo ON diztudo.classificacoes_prontas USING btree (arquivo_id);

CREATE INDEX concursos_orgao ON diztudo.concursos USING btree (orgao_id);

CREATE INDEX documentos_deposito ON diztudo.documentos USING btree (banca, deposito);

CREATE INDEX edital_blocos_cargo ON diztudo.edital_blocos USING btree (cargo_id);

CREATE INDEX edital_cargos_cargo ON diztudo.edital_cargos USING btree (cargo_id);

CREATE INDEX edital_cargos_concurso ON diztudo.edital_cargos USING btree (concurso_id);

CREATE INDEX edital_cargos_evento ON diztudo.edital_cargos USING btree (evento_id);

CREATE INDEX edital_conteudos_bloco ON diztudo.edital_conteudos USING btree (bloco_id);

CREATE INDEX edital_conteudos_disciplina ON diztudo.edital_conteudos USING btree (disciplina);

CREATE INDEX edital_estruturas_prontas_pendentes ON diztudo.edital_estruturas_prontas USING btree (criado_em) WHERE (aplicada_em IS NULL);

CREATE INDEX edital_extracoes_em ON diztudo.edital_extracoes USING btree (em);

CREATE INDEX edital_topico_assuntos_busca ON diztudo.edital_topico_assuntos USING btree (disciplina, assunto);

CREATE UNIQUE INDEX edital_topico_assuntos_chave ON diztudo.edital_topico_assuntos USING btree (topico_id, disciplina, COALESCE(assunto, ''::text));

CREATE INDEX edital_topicos_assunto ON diztudo.edital_topicos USING btree (disciplina, assunto);

CREATE INDEX familia_concursos_ano ON diztudo.familia_concursos USING btree (familia, ano);

CREATE INDEX familia_concursos_concurso ON diztudo.familia_concursos USING btree (familia, concurso_id);

CREATE INDEX familias_filtro ON diztudo.familias USING btree (banca, disciplina, assunto);

CREATE INDEX fila_pdf_pendente ON diztudo.fila_pdf USING btree (arquivo_id) WHERE (situacao = 'pendente'::text);

CREATE INDEX fila_questoes_base ON diztudo.fila_questoes USING btree (base) WHERE (base IS NOT NULL);

CREATE INDEX fila_questoes_separado ON diztudo.fila_questoes USING btree (arquivo_id) WHERE (situacao = 'separado'::text);

CREATE INDEX fila_texto_extraido_em ON diztudo.fila_texto USING btree (extraido_em);

CREATE INDEX fila_texto_pendente ON diztudo.fila_texto USING btree (arquivo_id) WHERE (situacao = 'pendente'::text);

CREATE UNIQUE INDEX mv_edital_assuntos_039_chave ON diztudo.mv_edital_assuntos USING btree (banca, disciplina, assunto);

CREATE UNIQUE INDEX mv_edital_assuntos_chave ON diztudo.mv_edital_assuntos_028 USING btree (banca, disciplina, assunto);

CREATE UNIQUE INDEX mv_edital_disciplinas_039_chave ON diztudo.mv_edital_disciplinas USING btree (banca, disciplina, bloco);

CREATE UNIQUE INDEX mv_edital_disciplinas_chave ON diztudo.mv_edital_disciplinas_028 USING btree (banca, disciplina, bloco);

CREATE UNIQUE INDEX mv_incidencia_ano_chave ON diztudo.mv_incidencia_ano USING btree (banca, ano, disciplina, assunto, bloco);

CREATE UNIQUE INDEX mv_incidencia_cargo_chave ON diztudo.mv_incidencia_cargo USING btree (cargo_chave, banca, disciplina, assunto, bloco);

CREATE UNIQUE INDEX mv_incidencia_orgao_chave ON diztudo.mv_incidencia_orgao USING btree (orgao_id, banca, disciplina, assunto, bloco);

CREATE INDEX operarios_banca ON diztudo.operarios USING btree (banca, visto_em);

CREATE INDEX orgao_apelidos_orgao ON diztudo.orgao_apelidos USING btree (orgao_id);

CREATE UNIQUE INDEX questoes_expurgo_chave ON diztudo.questoes_expurgo USING btree (etapa, motivo, arquivo_id, COALESCE((numero)::integer, '-1'::integer));

CREATE INDEX questoes_expurgo_hash ON diztudo.questoes_expurgo USING btree (hash) WHERE (hash IS NOT NULL);

CREATE INDEX questoes_expurgo_situacao ON diztudo.questoes_expurgo USING btree (situacao, etapa, banca);

CREATE INDEX recarga_questoes_pendentes ON diztudo.recarga_questoes USING btree (base, concurso_id) WHERE (situacao = 'pendente'::text);

CREATE INDEX sessoes_expira ON diztudo.sessoes USING btree (expira_em);

CREATE INDEX sessoes_usuario ON diztudo.sessoes USING btree (usuario_id);

CREATE INDEX tax_prep_pares_situacao ON diztudo.tax_prep_pares USING btree (origem, situacao);

CREATE TRIGGER acervo_arquivos_categoria BEFORE INSERT OR UPDATE OF tipo ON diztudo.acervo_arquivos FOR EACH ROW EXECUTE FUNCTION diztudo.acervo_arquivos_categoria();

CREATE TRIGGER tax_prep_pares_historico AFTER UPDATE ON diztudo.tax_prep_pares FOR EACH ROW EXECUTE FUNCTION diztudo.tax_prep_registrar();

