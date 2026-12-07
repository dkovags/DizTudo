-- Limpeza final do registro dos armazenamentos (autorizada pelo Diego em 06/12/2026): as credenciais já estão em
-- config/armazenamentos.php (conferidas uma a uma) ou no config.php; o banco deixa de guardá-las.
-- Ordem: 1) apagar os valores (feito logo após a autorização); 2) remover as colunas, depois de implantado o código que
-- não as menciona mais (Depositos::organizar sem chave/segredo no insert).
update diztudo.acervo_armazenamentos set chave = null, segredo = null where credencial <> 'banco';
alter table diztudo.acervo_armazenamentos drop column if exists chave, drop column if exists segredo;
