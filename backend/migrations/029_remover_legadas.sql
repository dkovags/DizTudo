-- Remoção das tabelas legadas (autorizada pelo Diego em 06/12/2026). Cópia antes da remoção no armazenamento:
-- diztudo-arquivos/provas/documentos/legado/tabelas_legadas_2026-12-06.json
--   diztudo.estado        estado da versão anterior (Data API do Neon), substituído por estado_usuario; 1 linha, mais
--                         antiga que a cópia da API
--   diztudo.acervo_itens  itens do acervo da 010, substituídos pelas bases de questões (014); vazia
-- A função estado_legado continua existindo, sem linhas, para o login não depender do 'migracao.legado' do config.php.
begin;
create or replace function diztudo.estado_legado(p_email text)
returns table (dados jsonb, provas jsonb, atualizado_em timestamptz)
language sql stable security definer
set search_path = pg_catalog, pg_temp
as $$
  select null::jsonb, null::jsonb, null::timestamptz where false
$$;
drop table if exists diztudo.estado;
drop table if exists diztudo.acervo_itens;
commit;
