-- DizTudo – leitura do estado gravado pela versão anterior (Data API do Neon, diztudo.estado com o id do Neon Auth).
-- A API não enxerga neon_auth nem diztudo.estado: lê por esta função, que roda com os direitos do dono.
-- Regra da virada: enquanto a cópia da API não for gravada (versao = 0), ou se a versão antiga for mais nova,
-- a API traz o estado antigo. Depois da virada a versão antiga deixa de gravar, e a da API vale.
-- Com a virada confirmada: 'migracao' => ['legado' => false] no config.php e, se quiser, drop desta função.

begin;

create or replace function diztudo.estado_legado(p_email text)
returns table (dados jsonb, provas jsonb, atualizado_em timestamptz)
language sql stable security definer
set search_path = pg_catalog, pg_temp
as $$
  select e.dados, e.provas, e.atualizado_em
  from diztudo.estado e
  join neon_auth."user" u on u.id::text = e.user_id
  where lower(u.email) = lower(p_email)
  order by e.atualizado_em desc
  limit 1
$$;

revoke all on function diztudo.estado_legado(text) from public;

commit;
