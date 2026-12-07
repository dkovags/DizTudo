-- Migração 033: referências cruzadas entre disciplinas, sem duplicar conceitos.
-- A migração apenas cria a estrutura; a revisão/importação da taxonomia é independente.
begin;
create table if not exists diztudo.assunto_disciplina (
 disciplina_exibicao text not null references diztudo.disciplinas(codigo),
 disciplina_canonica text not null,
 assunto_canonico text not null,
 incluir_filhos boolean not null default false,
 contexto text not null default 'geral' check (contexto in ('geral','edital_composto')),
 ativo boolean not null default true,
 primary key (disciplina_exibicao, disciplina_canonica, assunto_canonico),
 foreign key (disciplina_canonica, assunto_canonico) references diztudo.assuntos(disciplina,codigo),
 check (disciplina_exibicao <> disciplina_canonica)
);
create table if not exists diztudo.assunto_alias (
 disciplina_legado text not null,
 codigo_legado text not null,
 disciplina_canonica text not null,
 assunto_canonico text not null,
 primary key (disciplina_legado,codigo_legado),
 foreign key (disciplina_legado,codigo_legado) references diztudo.assuntos(disciplina,codigo),
 foreign key (disciplina_canonica,assunto_canonico) references diztudo.assuntos(disciplina,codigo),
 check ((disciplina_legado,codigo_legado) <> (disciplina_canonica,assunto_canonico))
);
create or replace view diztudo.catalogo_assuntos as
with folhas as (
 select a.disciplina, a.codigo, a.nome, a.pai, a.ordem,
        coalesce(p.nome,a.nome) as grupo
 from diztudo.assuntos a
 join diztudo.disciplinas d on d.codigo=a.disciplina and d.ativa
 left join diztudo.assuntos p on p.disciplina=a.disciplina and p.codigo=a.pai
 where a.ativo
   and (a.pai is null or p.ativo)
   and not exists (select 1 from diztudo.assuntos f where f.disciplina=a.disciplina and f.pai=a.codigo and f.ativo)
   and not exists (select 1 from diztudo.assunto_alias x where x.disciplina_legado=a.disciplina and x.codigo_legado=a.codigo)
), entradas as (
 select f.disciplina as disciplina_exibicao, f.disciplina as disciplina_canonica,
        f.codigo as assunto_canonico, f.nome, f.grupo, f.ordem, false as referencia, 'geral'::text as contexto
 from folhas f
 union all
 select r.disciplina_exibicao, f.disciplina, f.codigo, f.nome, f.grupo, f.ordem, true, r.contexto
 from diztudo.assunto_disciplina r
 join diztudo.disciplinas d on d.codigo=r.disciplina_exibicao and d.ativa
 join diztudo.assuntos a on a.disciplina=r.disciplina_canonica and a.codigo=r.assunto_canonico and a.ativo
 join folhas f on f.disciplina=r.disciplina_canonica and (f.codigo=r.assunto_canonico or (r.incluir_filhos and f.pai=r.assunto_canonico))
 where r.ativo
   and not exists (select 1 from diztudo.assunto_alias x where x.disciplina_legado=a.disciplina and x.codigo_legado=a.codigo)
)
select distinct on (disciplina_exibicao,disciplina_canonica,assunto_canonico)
 disciplina_exibicao,disciplina_canonica,assunto_canonico,nome,grupo,ordem,referencia,contexto
from entradas
order by disciplina_exibicao,disciplina_canonica,assunto_canonico,referencia,case when contexto='geral' then 0 else 1 end;
grant select on diztudo.catalogo_assuntos to diztudo_api;
commit;
