-- Registro único dos armazenamentos (depósitos S3) do acervo: todos ficam em acervo_armazenamentos (banca, ordem,
-- endereço, prioridade de CPU, tarefa própria), e as credenciais saem do banco.
--   credencial  onde estão a chave e o segredo: 'banco' (colunas chave/segredo, como antes), 'arquivo'
--               (config/armazenamentos.php no servidor, fora do Git) ou 'config:<bloco>' (bloco do config.php)
--   prioridade  1 a 3 (3 = maior), vira o nice da tarefa da banca no cPanel
--   disparar    a banca tem tarefa própria (já existia)
-- O comando `php bin/acervo.php depositos` registra os blocos do config.php que ainda não estão aqui e exporta as
-- credenciais do banco para config/armazenamentos.php, conferindo cada depósito; só depois, com autorização do Diego,
-- chave e segredo são apagados do banco e as colunas removidas.
alter table diztudo.acervo_armazenamentos alter column chave drop not null;
alter table diztudo.acervo_armazenamentos alter column segredo drop not null;
alter table diztudo.acervo_armazenamentos add column if not exists credencial text not null default 'banco';
alter table diztudo.acervo_armazenamentos add column if not exists prioridade smallint not null default 1 check (prioridade between 1 and 3);
alter table diztudo.acervo_armazenamentos add column if not exists conferido_em timestamptz;
update diztudo.acervo_armazenamentos set prioridade = 3 where banca = 'cebraspe';
update diztudo.acervo_armazenamentos set prioridade = 2 where banca = 'fcc';
grant select, insert, update on diztudo.acervo_armazenamentos to diztudo_api;
