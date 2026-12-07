-- Visão conservadora: indício não equivale a confirmação de que ainda não existe edital.
create or replace view diztudo.radar_situacao as
select c.id as certame_id,
 case when t.tipo is not null then t.tipo
      when e.data_evidencia >= current_date-180 then 'indicio_pre_edital'
      else 'situacao_a_verificar' end as situacao,
 e.tipo as ultima_evidencia,
 e.data_evidencia as data_evidencia
from diztudo.radar_certames c
left join lateral (
 select a.tipo
 from diztudo.radar_atos a
 where a.certame_id=c.id and a.tipo in ('edital_publicado','cancelado','revogado','suspenso')
 order by a.publicado_em desc nulls last,a.id desc limit 1
) t on true
left join lateral (
 select a.tipo, coalesce(a.publicado_em,
 case when (a.conteudo->>'data_ato') ~ '^[0-9]{4}-[0-9]{2}-[0-9]{2}$' then (a.conteudo->>'data_ato')::date end) data_evidencia
 from diztudo.radar_atos a where a.certame_id=c.id
 order by data_evidencia desc nulls last,a.id desc limit 1
) e on true;
grant select on diztudo.radar_situacao to diztudo_api;
