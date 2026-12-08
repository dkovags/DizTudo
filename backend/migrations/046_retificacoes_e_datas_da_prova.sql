-- Migração 046 (central): retificações e mudanças de data no acervo e data da prova lida sem IA (pedido do Diego em
-- 08/12/2026).
--
-- 1. Publicações que completam ou alteram o edital de abertura passam a valer como edital_retificacao (PDF e texto
--    guardados), em vez de ficarem só no catálogo como edital_outro:
--    - em todas as bancas, as que mudam ou informam a data das provas (alteração de data, remarcação, adiamento, nova
--      data, alteração do cronograma, "Informações sobre as provas"), exceto datas de outras etapas (TAF, oral, títulos,
--      perícia, inscrição) e publicações de resultados, convocações e candidatos;
--    - no Cebraspe, as retificações do Edital nº 1, do cronograma ou do conteúdo, cuja descrição quase nunca diz
--      "abertura" (a regra antiga só aceitava retificação com essa palavra).
--    Mesma regra de RegrasAcervo::complementoDoEdital e RegrasAcervo::tipoEdital. Os arquivos reclassificados entram nas
--    filas de PDF e de texto.
-- 2. edital_datas: data de aplicação das provas objetivas lida no texto de cada edital de abertura ou retificação
--    (RegrasEdital::dataProvaCronograma, sem IA). O concurso fica com a data do documento publicado por último.
begin;
create table if not exists diztudo.edital_datas (
    arquivo_id  bigint primary key references diztudo.acervo_arquivos(id) on delete cascade,
    data_prova  date,
    erro        text,
    lido_em     timestamptz not null default now()
);
grant select, insert, update, delete on diztudo.edital_datas to diztudo_api;

-- status e pdf_status: colunas antigas, mantidas só até a limpeza (a sincronização das filas lê delas)
with r as (
select a.id
  from diztudo.acervo_arquivos a
  cross join lateral (select upper(coalesce(a.descricao, '')) as d) x
 where a.tipo = 'edital_outro' and a.documento_id is null and a.nome_arquivo ~* '\.pdf$'
   and x.d !~ 'RESULTADO|CONVOCA|RELA[ÇC][ÃA]O D|LISTA|GABARITO|NOME|CANDIDAT|SUB JUDICE|RECURSO|DEFERID|EXCLUS|CHAMADA|MATR[ÍI]CULA|COMISS'
   and (
        -- informações sobre as provas (todas as bancas)
        x.d ~ 'INFORMA[ÇC][ÕO]ES (SOBRE |D[AO]S? )?(A )?(APLICA[ÇC][ÃA]O D[AO]S? |REALIZA[ÇC][ÃA]O D[AO]S? )?PROVAS?\y'
        -- mudança de data das provas (todas as bancas)
     or (x.d ~ '(ALTERA[ÇC][ÃA]O|RETIFICA[ÇC][ÃA]O|NOVAS?) D[AEO]S? DATAS?|REMARCA|ADIAMENTO|NOVAS? DATAS?|ALTERA[ÇC][ÃA]O DO CRONOGRAMA'
         and x.d !~ 'INSCRI|ISEN[ÇC]|PAGAMENTO|TAXA|\yTAF\y|APTID|ORAL|PR[ÁA]TICA|T[ÍI]TULOS|HETEROIDENT|PER[ÍI]CIA|LINK|AGENDAMENTO'
         and (x.d ~ 'PROVAS? OBJETIVA|APLICA[ÇC][ÃA]O D[AO]S? PROVAS?|PROVAS? DISCURSIVA|CRONOGRAMA|EDITAL N[ºO°.]*\s*0?1\y|EDITAL DE ABERTURA|DO CONCURSO'
              or x.d ~ '^[^–-]*[–-]\s*(ALTERA[ÇC][ÃA]O|RETIFICA[ÇC][ÃA]O) D[AE]S? DATAS?\s*$'))
        -- retificações do edital normativo no Cebraspe
     or (a.banca = 'cebraspe' and x.d ~ 'RETIFICA|ERRATA'
         and (x.d ~ 'EDITAL N[ºO°.]*\s*0?1\y|EDITAL DE ABERTURA|EDITAL NORMATIVO|CRONOGRAMA|CONTE[ÚU]DO|DISCIPLINA'
              or x.d ~ '^[^–-]*[–-]\s*(RETIFICA[ÇC](ÃO|ÕES)|ERRATA)\s*([–-]\s*(TXT|EM VLIBRAS|VLIBRAS))?\s*$'))
   )
),
u as (update diztudo.acervo_arquivos a set tipo = 'edital_retificacao', status = 'pendente', pdf_status = 'pendente'
        from r where a.id = r.id returning a.id),
p as (insert into diztudo.fila_pdf (arquivo_id, situacao) select id, 'pendente' from u
        on conflict (arquivo_id) do update set situacao = 'pendente', tentativas = 0, erro = null, atualizado_em = now()
        where diztudo.fila_pdf.situacao <> 'guardado')
insert into diztudo.fila_texto (arquivo_id, situacao) select id, 'pendente' from u
    on conflict (arquivo_id) do update set situacao = 'pendente', tentativas = 0, erro = null, atualizado_em = now()
    where diztudo.fila_texto.situacao <> 'extraido';
commit;
