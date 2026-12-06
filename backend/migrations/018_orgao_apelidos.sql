-- Apelidos dos órgãos: todas as formas pelas quais o mesmo órgão aparece nas fontes ("TCE-PB", "Tribunal de Contas do
-- Estado da Paraíba", "TRT 3ª Região", "Tribunal Regional do Trabalho da 3ª Região"), na forma compacta (minúsculas, sem
-- acento, sem espaços). Um nome novo que tenha qualquer apelido em comum com um órgão já conhecido é esse órgão; se tiver
-- apelidos de dois órgãos, os dois são juntados. origem: nome, sigla, gerada (iniciais do nome por extenso) ou manual
-- (cadastrada à mão, para os casos que as regras não pegam). Os concursos agrupados passam a usar o número do órgão na chave
-- ("o:<id do órgão>:<ano>"), para que apelidos diferentes do mesmo órgão caiam no mesmo concurso.
begin;
create table if not exists diztudo.orgao_apelidos (
    apelido   text primary key,
    orgao_id  integer not null references diztudo.orgaos(id) on delete cascade,
    origem    text not null check (origem in ('nome', 'sigla', 'gerada', 'manual'))
);
create index if not exists orgao_apelidos_orgao on diztudo.orgao_apelidos (orgao_id);
grant select, insert, update, delete on diztudo.orgao_apelidos to diztudo_api;
commit;
