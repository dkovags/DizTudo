-- Papel de banco só para a API: grava as tabelas novas, lê a lista de autorizados e não enxerga neon_auth
-- nem a tabela antiga (só pela função estado_legado).
-- Crie o papel pelo console do Neon (Roles → New role: diztudo_api), que gera a senha, e depois rode isto.

begin;
grant usage on schema diztudo to diztudo_api;
grant select, insert, update, delete on diztudo.usuarios, diztudo.sessoes, diztudo.oauth_estados,
  diztudo.estado_usuario, diztudo.ia_uso to diztudo_api;
grant select on diztudo.autorizados to diztudo_api;
grant execute on function diztudo.estado_legado(text) to diztudo_api;
commit;
