-- Classificação explícita de cada arquivo do acervo: edital, prova, gabarito (inclui o padrão de resposta das
-- discursivas) ou outro. "categoria" vem do "tipo" e é mantida pelo próprio banco (gatilho); a lista de tipos é fechada.
-- Coluna comum + gatilho, em vez de coluna gerada: a gerada reescreveria a tabela inteira (com os textos) de uma vez.
begin;
create or replace function diztudo.categoria_arquivo(tipo text) returns text language sql immutable as $$
    select case
        when tipo in ('edital_abertura', 'edital_retificacao', 'edital_outro') then 'edital'
        when tipo in ('prova_objetiva', 'prova_outro_tipo', 'discursiva') then 'prova'
        when tipo in ('gabarito', 'gabarito_preliminar', 'gabarito_definitivo', 'padrao_resposta') then 'gabarito'
        else 'outro'
    end
$$;
alter table diztudo.acervo_arquivos add column if not exists categoria text;
create or replace function diztudo.acervo_arquivos_categoria() returns trigger language plpgsql as $$
begin
    new.categoria := diztudo.categoria_arquivo(new.tipo);
    return new;
end
$$;
drop trigger if exists acervo_arquivos_categoria on diztudo.acervo_arquivos;
create trigger acervo_arquivos_categoria before insert or update of tipo on diztudo.acervo_arquivos
    for each row execute function diztudo.acervo_arquivos_categoria();
update diztudo.acervo_arquivos set categoria = diztudo.categoria_arquivo(tipo) where categoria is distinct from diztudo.categoria_arquivo(tipo);
alter table diztudo.acervo_arquivos alter column categoria set not null;
alter table diztudo.acervo_arquivos drop constraint if exists acervo_arquivos_categoria_check;
alter table diztudo.acervo_arquivos add constraint acervo_arquivos_categoria_check check (categoria in ('edital', 'prova', 'gabarito', 'outro'));
alter table diztudo.acervo_arquivos drop constraint if exists acervo_arquivos_tipo_check;
alter table diztudo.acervo_arquivos add constraint acervo_arquivos_tipo_check check (tipo in (
    'edital_abertura', 'edital_retificacao', 'edital_outro',
    'prova_objetiva', 'prova_outro_tipo', 'discursiva',
    'gabarito', 'gabarito_preliminar', 'gabarito_definitivo', 'padrao_resposta', 'outro'));
grant execute on function diztudo.categoria_arquivo(text) to diztudo_api;
commit;
