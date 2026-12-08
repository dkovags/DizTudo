-- Migração 049 (central): partes de estruturas de edital prontas. O JSON de um edital grande passa de 50 KB e não cabe
-- numa chamada só pelas ferramentas do Claude; ele é gravado em partes (texto) e montado em edital_estruturas_prontas
-- quando todas chegam:
--   insert into diztudo.edital_estruturas_prontas (arquivo_id, estrutura, fonte)
--   select arquivo_id, string_agg(texto, '' order by parte)::jsonb, 'claude:haiku-5.5' from diztudo.edital_estruturas_partes
--    where arquivo_id = ? group by arquivo_id having count(*) = max(total)
--   on conflict (arquivo_id) do update set estrutura = excluded.estrutura, criado_em = now(), aplicada_em = null, erro = null;
create table if not exists diztudo.edital_estruturas_partes (
    arquivo_id  bigint not null references diztudo.acervo_arquivos(id) on delete cascade,
    parte       smallint not null,
    total       smallint not null,
    texto       text not null,
    criado_em   timestamptz not null default now(),
    primary key (arquivo_id, parte)
);
grant select, insert, update, delete on diztudo.edital_estruturas_partes to diztudo_api;
