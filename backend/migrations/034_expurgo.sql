-- Migração 034: tabela de expurgo, com os arquivos que não deram certo e não vão dar só tentando de novo (download
-- recusado, arquivo removido da fonte, link que não leva a um PDF). Um registro por arquivo e etapa, com o concurso, o
-- ano, a banca, o órgão, o erro original e a causa provável. Nada é apagado de acervo_arquivos nem das filas: o arquivo
-- continua como falhou na sua fila e aqui fica o registro para consulta, revisão manual ou busca em outra fonte.
begin;
create table if not exists diztudo.acervo_expurgo (
    arquivo_id bigint not null references diztudo.acervo_arquivos(id) on delete cascade,
    etapa text not null check (etapa in ('pdf', 'texto', 'questoes')),
    banca text not null,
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
    causa text not null check (causa in ('acesso_negado_pela_fonte', 'removido_da_fonte', 'fonte_sem_resposta', 'link_nao_e_pdf',
        'pdf_sem_texto', 'pdf_corrompido', 'nome_corrompido_na_fonte', 'video', 'outra')),
    recuperavel boolean not null default false,   -- vale tentar de novo mais tarde (fonte fora do ar) ou por outro caminho
    observacao text,
    registrado_em timestamptz not null default now(),
    primary key (arquivo_id, etapa)
);
create index if not exists acervo_expurgo_banca on diztudo.acervo_expurgo (banca, causa);
grant select, insert, update, delete on diztudo.acervo_expurgo to diztudo_api;

-- ano pelo código do evento ou pelo link quando o evento não traz: "senado11" = 2011, "...-2014-..." = 2014
create or replace function diztudo.ano_do_codigo(p_evento text, p_url text) returns smallint language sql immutable as $$
    select coalesce(substring(p_evento from '(?:^|[^0-9])((?:19|20)[0-9]{2})(?:[^0-9]|$)')::smallint,
        case when p_evento ~ '[a-z]([0-9]{2})$' then (case when substring(p_evento from '([0-9]{2})$')::int <= 30 then 2000 else 1900 end
            + substring(p_evento from '([0-9]{2})$')::int)::smallint end,
        substring(p_url from '(?:^|[^0-9])((?:19|20)[0-9]{2})(?:[^0-9]|$)')::smallint)
$$;

-- registra (e atualiza) as falhas atuais das filas de PDF e de texto; a falha de texto de um arquivo que nem foi baixado
-- não entra (o registro de PDF já conta)
create or replace function diztudo.registrar_expurgo() returns jsonb language sql security definer set search_path = diztudo, public as $$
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
$$;
revoke all on function diztudo.registrar_expurgo() from public;
grant execute on function diztudo.registrar_expurgo() to diztudo_api;   -- a manutenção atualiza o expurgo a cada rodada
commit;
