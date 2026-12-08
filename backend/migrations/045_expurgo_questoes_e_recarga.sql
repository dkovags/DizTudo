-- Migração 045 (central): expurgo de questões e recarga dos cadernos do Cebraspe (pedido do Diego em 08/12/2026).
--
-- questoes_expurgo: registros inconsistentes encontrados no tratamento das questões, para tratamento posterior. Um
--   registro por etapa, motivo, caderno e questão (numero nulo = o caderno inteiro). Nada é apagado por estar aqui: a
--   tabela só guarda o que foi visto, com os dados úteis (textos, hashes, classificação, gabarito) em detalhe.
--   Etapas: separacao (caderno que não separou), quarentena (questão segurada na carga), recarga (diferenças entre a
--   carga antiga e a nova separação), classificacao (classificação duvidosa ou trecho que não é questão), gabarito,
--   edital (assunto fora do conteúdo programático).
--   situacao: pendente (a tratar), tratado (já resolvido, fica como histórico), descartado (não é problema).
--
-- recarga_questoes: cadernos a recarregar nas bases depois de uma correção do separador. O processo da carga do grupo
--   cebraspe pega um concurso por vez: guarda as classificações atuais como prontas com o hash novo, apaga os cadernos
--   do concurso na base e os devolve à fila como 'separado', para a carga gravá-los de novo com o separador corrigido.
begin;
create table if not exists diztudo.questoes_expurgo (
    id             bigserial primary key,
    etapa          text not null check (etapa in ('separacao', 'quarentena', 'recarga', 'classificacao', 'gabarito', 'edital')),
    motivo         text not null,
    banca          text not null,
    evento         text,
    concurso_id    bigint,
    arquivo_id     bigint not null references diztudo.acervo_arquivos(id) on delete cascade,
    numero         smallint,
    hash           text,
    base           text,
    detalhe        jsonb not null default '{}',
    situacao       text not null default 'pendente' check (situacao in ('pendente', 'tratado', 'descartado')),
    observacao     text,
    registrado_em  timestamptz not null default now(),
    atualizado_em  timestamptz not null default now(),
    tratado_em     timestamptz
);
create unique index if not exists questoes_expurgo_chave on diztudo.questoes_expurgo (etapa, motivo, arquivo_id, (coalesce(numero, -1)));
create index if not exists questoes_expurgo_situacao on diztudo.questoes_expurgo (situacao, etapa, banca);
create index if not exists questoes_expurgo_hash on diztudo.questoes_expurgo (hash) where hash is not null;
grant select, insert, update, delete on diztudo.questoes_expurgo to diztudo_api;
grant usage, select on sequence diztudo.questoes_expurgo_id_seq to diztudo_api;

create table if not exists diztudo.recarga_questoes (
    arquivo_id   bigint primary key references diztudo.acervo_arquivos(id) on delete cascade,
    base         text not null,
    concurso_id  bigint not null,
    motivo       text not null,
    situacao     text not null default 'pendente' check (situacao in ('pendente', 'feito', 'falhou')),
    detalhe      jsonb not null default '{}',
    criado_em    timestamptz not null default now(),
    feito_em     timestamptz
);
create index if not exists recarga_questoes_pendentes on diztudo.recarga_questoes (base, concurso_id) where situacao = 'pendente';
grant select, insert, update, delete on diztudo.recarga_questoes to diztudo_api;

-- cadernos do Cebraspe já gravados nas bases, para recarregar com o separador corrigido (commit ce14136: comando do
-- grupo seguinte colado no fim do item)
insert into diztudo.recarga_questoes (arquivo_id, base, concurso_id, motivo)
select q.arquivo_id, q.base, e.concurso_id, 'comando_colado_ce14136'
  from diztudo.fila_questoes q
  join diztudo.acervo_arquivos a on a.id = q.arquivo_id
  join diztudo.acervo_eventos e on e.banca = a.banca and e.codigo = a.evento
 where a.banca = 'cebraspe' and q.situacao in ('carregado', 'classificado') and q.base in ('cebraspe', 'cebraspe_antigas')
   and e.concurso_id is not null
on conflict (arquivo_id) do nothing;

-- cadernos que não separaram (revisar e sem_questoes), com os problemas apontados pela separação
insert into diztudo.questoes_expurgo (etapa, motivo, banca, evento, concurso_id, arquivo_id, detalhe)
select 'separacao', q.situacao, a.banca, a.evento, e.concurso_id, a.id,
       jsonb_build_object('problemas', coalesce(to_jsonb(q.problemas), '[]'::jsonb), 'questoes', q.questoes, 'formato', q.formato,
                          'descricao', a.descricao, 'nome_arquivo', a.nome_arquivo)
  from diztudo.fila_questoes q
  join diztudo.acervo_arquivos a on a.id = q.arquivo_id
  left join diztudo.acervo_eventos e on e.banca = a.banca and e.codigo = a.evento
 where q.situacao in ('revisar', 'sem_questoes')
on conflict (etapa, motivo, arquivo_id, (coalesce(numero, -1))) do update set detalhe = excluded.detalhe, atualizado_em = now();
commit;
