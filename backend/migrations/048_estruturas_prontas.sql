-- Migração 048 (central): estruturas de edital prontas (pedido do Diego em 08/12/2026: estruturar o conteúdo
-- programático dos concursos com provas carregadas, com subagentes do Claude, sem gastar a IA paga). Cada linha é o
-- JSON no formato de RegrasEdital::promptTodos, com dois acréscimos opcionais por disciplina: "disciplina" (código da
-- taxonomia) e tópicos como objetos {"texto": "...", "assuntos": [{"disciplina": "adm", "assunto": "a07s01"}]}.
-- A manutenção do servidor aplica as prontas sem IA (EstruturaEditaisService): grava cargos, blocos, conteúdos,
-- tópicos e a ligação tópico → assunto (edital_topico_assuntos), só com códigos ativos da taxonomia.
create table if not exists diztudo.edital_estruturas_prontas (
    arquivo_id   bigint primary key references diztudo.acervo_arquivos(id) on delete cascade,
    estrutura    jsonb not null,
    fonte        text not null,
    criado_em    timestamptz not null default now(),
    aplicada_em  timestamptz,
    erro         text
);
create index if not exists edital_estruturas_prontas_pendentes on diztudo.edital_estruturas_prontas (criado_em) where aplicada_em is null;
grant select, insert, update on diztudo.edital_estruturas_prontas to diztudo_api;
