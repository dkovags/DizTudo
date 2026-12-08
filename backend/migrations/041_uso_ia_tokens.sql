-- Tokens gastos por dia na classificação de questões (PD0021), para medir o custo real com uma IA paga.
begin;
alter table diztudo.acervo_uso_ia add column if not exists tokens_entrada bigint not null default 0;
alter table diztudo.acervo_uso_ia add column if not exists tokens_saida bigint not null default 0;
commit;
