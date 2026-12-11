#!/bin/bash
# PD0031 – F3: ensaio de carga na micro-2 (só roda depois do sim do Diego no chat).
# Roda solto na VM (systemd-run), base a base, da menor para a maior e o central por último:
#   1. abre no Neon uma transação só leitura (repeatable read) e exporta o snapshot;
#   2. pg_dump -Fc dessa foto (papel neondb_owner, conexão direta, TLS);
#   3. na mesma foto, tira as impressões digitais do Neon (contagem e md5 de todas as tabelas, índices,
#      restrições, gatilhos, funções, visões, sequências, extensões, colunas e permissões do diztudo_api)
#      e gera os GRANT do diztudo_api; fecha a transação;
#   4. pg_restore --no-owner --no-privileges --role=dono_<base> numa transação única na base vazia da VM;
#   5. aplica os GRANT, tira as mesmas impressões na VM e compara; confere sequências >= max(id).
# Para na primeira falha. No Neon só lê (nada é escrito nem apagado). Senhas ficam só no arquivo de
# serviço em /run (tmpfs, 600, apagado no fim); o resultado tem só linhas chave=valor sem segredo.
set -uo pipefail
export LC_ALL=C
umask 077
B=${F3_BIN:-/usr/pgsql-17/bin}
W=${F3_DIR:-/var/lib/diztudo-f3}
S=${F3_SVC:-/run/diztudo-f3}
export PGSERVICEFILE="$S/pg_service.conf"
R="$W/resultado.env"
ORDEM=${F3_ORDEM:-"cebraspe_antigas:q_cebraspe_antigas grupo_b:q_grupo_b fgv:q_fgv fcc:q_fcc cebraspe:q_cebraspe grupo_a:q_grupo_a central:central"}
pg_l() { if [ -n "${F3_TESTE:-}" ]; then "$@"; else runuser -u postgres -- "$@"; fi; }
psql_l() { pg_l "$B/psql" -X -w -At -v ON_ERROR_STOP=1 "$@"; }
out() { printf '%s\n' "$1" >> "$R"; }
limpa() { printf '%s' "$1" | tr -c 'A-Za-z0-9_.:-' '_' | cut -c1-80; }
fim() { rm -rf "$S"; rm -f "$W"/*.dump "$W"/*.lista; out "F3_FIM=1"; }
trap fim EXIT

AJUSTES="set search_path = ''; set timezone = 'UTC'; set datestyle = 'ISO, YMD'; set intervalstyle = 'postgres';
set extra_float_digits = 1; set bytea_output = 'hex'; set work_mem = '64MB';"

# Impressões digitais: uma linha "categoria|quantidade|md5" por item. Mesma consulta no Neon e na VM.
read -r -d '' DIGITAIS <<'SQL'
select format('select %L||''|''||count(*)||''|''||coalesce(md5(string_agg(h, '''' order by h)),''-'') from (select md5(t::text) h from %s t) s',
              case c.relkind when 'm' then 'mv:' else 'tab:' end || c.oid::regclass::text, c.oid::regclass)
from pg_class c join pg_namespace n on n.oid = c.relnamespace
where c.relkind in ('r','m') and n.nspname not in ('pg_catalog','information_schema') and n.nspname not like 'pg\_toast%'
  and not exists (select 1 from pg_depend d where d.classid = 'pg_class'::regclass and d.objid = c.oid and d.deptype = 'e')
order by 1 \gexec
with x(cat, v) as (
  select 'esq:indices', pg_get_indexdef(i.indexrelid) from pg_index i join pg_class c on c.oid = i.indrelid
    join pg_namespace n on n.oid = c.relnamespace where n.nspname not in ('pg_catalog','information_schema') and n.nspname not like 'pg\_toast%'
  union all select 'esq:restricoes', co.conrelid::regclass::text || ' ' || co.conname || ' ' || pg_get_constraintdef(co.oid)
    from pg_constraint co join pg_namespace n on n.oid = co.connamespace where n.nspname not in ('pg_catalog','information_schema')
  union all select 'esq:gatilhos', pg_get_triggerdef(t.oid) from pg_trigger t where not t.tgisinternal
  union all select 'esq:funcoes', pg_get_functiondef(p.oid) from pg_proc p join pg_namespace n on n.oid = p.pronamespace
    where n.nspname not in ('pg_catalog','information_schema') and p.prokind in ('f','p')
      and not exists (select 1 from pg_depend d where d.classid = 'pg_proc'::regclass and d.objid = p.oid and d.deptype = 'e')
  union all select 'esq:visoes', c.oid::regclass::text || ' ' || pg_get_viewdef(c.oid) from pg_class c join pg_namespace n on n.oid = c.relnamespace
    where c.relkind in ('v','m') and n.nspname not in ('pg_catalog','information_schema')
  union all select 'esq:sequencias', c.oid::regclass::text || ' ' || format_type(s.seqtypid, null) || ' ' || s.seqincrement || ' ' || s.seqmin || ' ' || s.seqmax || ' ' || s.seqcycle
    from pg_sequence s join pg_class c on c.oid = s.seqrelid
  union all select 'esq:extensoes', extname || ':' || extversion from pg_extension where extname <> 'plpgsql'
  union all select 'esq:colunas', a.attrelid::regclass::text || ' ' || row_number() over (partition by a.attrelid order by a.attnum) || ' ' || a.attname || ' ' || format_type(a.atttypid, a.atttypmod)
      || ' ' || a.attnotnull || ' ' || coalesce(pg_get_expr(ad.adbin, ad.adrelid), '') || ' ' || a.attidentity::text || a.attgenerated::text
    from pg_attribute a join pg_class c on c.oid = a.attrelid join pg_namespace n on n.oid = c.relnamespace
    left join pg_attrdef ad on ad.adrelid = a.attrelid and ad.adnum = a.attnum
    where a.attnum > 0 and not a.attisdropped and c.relkind in ('r','v','m','p') and n.nspname not in ('pg_catalog','information_schema')
  union all select 'esq:acl_api', 'esquema ' || n.nspname || ' ' || a.privilege_type from pg_namespace n, aclexplode(n.nspacl) a
    where a.grantee = 'diztudo_api'::regrole
  union all select 'esq:acl_api', 'rel ' || c.oid::regclass::text || ' ' || a.privilege_type from pg_class c, aclexplode(c.relacl) a
    where a.grantee = 'diztudo_api'::regrole
  union all select 'esq:acl_api', 'col ' || att.attrelid::regclass::text || '.' || att.attname || ' ' || a.privilege_type
    from pg_attribute att, aclexplode(att.attacl) a where a.grantee = 'diztudo_api'::regrole
  union all select 'esq:acl_api', 'fun ' || p.oid::regprocedure::text || ' ' || a.privilege_type from pg_proc p, aclexplode(p.proacl) a
    where a.grantee = 'diztudo_api'::regrole
  union all select 'esq:acl_api', 'padrao ' || d.defaclobjtype::text || ' ' || coalesce(n.nspname, '*') || ' ' || a.privilege_type
    from pg_default_acl d left join pg_namespace n on n.oid = d.defaclnamespace, aclexplode(d.defaclacl) a
    where a.grantee = 'diztudo_api'::regrole
)
select cat || '|' || count(*) || '|' || md5(string_agg(v, E'\n' order by v)) from x group by cat order by cat;
SQL

# GRANT do diztudo_api como estão no Neon; o dono passa de neondb_owner para dono_<base>.
read -r -d '' GERA_GRANTS <<'SQL'
select format('grant %s on schema %I to diztudo_api;', a.privilege_type, n.nspname)
  from pg_namespace n, aclexplode(n.nspacl) a where a.grantee = 'diztudo_api'::regrole
union all
select format('grant %s on %s %s to diztudo_api;', a.privilege_type, case when c.relkind = 'S' then 'sequence' else 'table' end, c.oid::regclass)
  from pg_class c, aclexplode(c.relacl) a where a.grantee = 'diztudo_api'::regrole
union all
select format('grant %s (%I) on table %s to diztudo_api;', a.privilege_type, att.attname, att.attrelid::regclass)
  from pg_attribute att, aclexplode(att.attacl) a where a.grantee = 'diztudo_api'::regrole
union all
select format('grant %s on routine %s to diztudo_api;', a.privilege_type, p.oid::regprocedure)
  from pg_proc p, aclexplode(p.proacl) a where a.grantee = 'diztudo_api'::regrole
union all
select format('alter default privileges for role %I %s grant %s on %s to diztudo_api;', :'dono',
              case when d.defaclnamespace = 0 then '' else format('in schema %I', n.nspname) end, a.privilege_type,
              case d.defaclobjtype when 'r' then 'tables' when 'S' then 'sequences' when 'f' then 'functions' when 'T' then 'types' when 'n' then 'schemas' end)
  from pg_default_acl d left join pg_namespace n on n.oid = d.defaclnamespace, aclexplode(d.defaclacl) a
  where a.grantee = 'diztudo_api'::regrole;
SQL

# Sequências da VM: o próximo valor tem de ficar acima do maior id da coluna dona (default ou identity).
read -r -d '' SEQUENCIAS <<'SQL'
select format('select (select coalesce(max(%I), 0) from %s) < (select case when is_called then last_value + 1 else last_value end from %s)',
              a.attname, a.attrelid::regclass, d.objid::regclass)
from pg_depend d join pg_class s on s.oid = d.objid and s.relkind = 'S'
join pg_attribute a on a.attrelid = d.refobjid and a.attnum = d.refobjsubid
where d.classid = 'pg_class'::regclass and d.refclassid = 'pg_class'::regclass and d.refobjsubid > 0 and d.deptype in ('a','i')
  and format_type(a.atttypid, null) in ('integer','bigint','smallint') \gexec
SQL

install -d -m 700 "$W"
[ -n "${F3_TESTE:-}" ] || chown postgres:postgres "$W"
: > "$R"
out "inicio=$(date -u +%FT%TZ)"
test -s "$PGSERVICEFILE" || { out "erro=servico_ausente"; exit 2; }
total=0; ok=0
for par in $ORDEM; do
  base=${par%%:*}; db=${par#*:}; dono="dono_$db"; total=$((total+1))
  out "PHASE=$base"
  out "mem_livre_mib_$base=$(awk '/^MemAvailable:/{printf "%d",$2/1024}' /proc/meminfo)"
  out "disco_livre_mib_$base=$(df -BM --output=avail "$W" | awk 'NR==2{gsub(/M/,"");print $1}')"
  n=$(psql_l -d "$db" -c "select count(*) from pg_class c join pg_namespace n on n.oid = c.relnamespace where c.relkind in ('r','p','m','v','S') and n.nspname not in ('pg_catalog','information_schema') and not exists (select 1 from pg_depend d where d.objid = c.oid and d.deptype = 'e')" 2>/dev/null) \
    || { out "erro_$base=base_vm_inacessivel"; break; }
  if [ "$n" != 0 ] && [ -n "${F3_LIMPAR:-}" ]; then
    # Reexecução do ensaio: só limpa se tudo o que há na base é do dono_<base> (carga do próprio ensaio; a F1 deixou vazia).
    alheios=$(psql_l -d "$db" -c "select count(*) from pg_class c join pg_namespace n on n.oid = c.relnamespace where n.nspname not in ('pg_catalog','information_schema') and n.nspname not like 'pg\_toast%' and c.relowner <> '$dono'::regrole and not exists (select 1 from pg_depend d where d.objid = c.oid and d.deptype = 'e')")
    if [ "$alheios" = 0 ]; then
      psql_l -d "$db" -q -c "drop owned by $dono" -c "grant connect, temporary on database $db to $dono" >/dev/null 2>&1 && out "limpa_$base=$n"
      n=$(psql_l -d "$db" -c "select count(*) from pg_class c join pg_namespace n on n.oid = c.relnamespace where c.relkind in ('r','p','m','v','S') and n.nspname not in ('pg_catalog','information_schema') and not exists (select 1 from pg_depend d where d.objid = c.oid and d.deptype = 'e')")
    else
      out "erro_$base=objetos_de_outro_dono_$alheios"; break
    fi
  fi
  [ "$n" = 0 ] || { out "erro_$base=base_vm_nao_vazia_$n"; break; }
  f="$W/$base.dump"; neon="$W/$base.neon"; vm="$W/$base.vm"; grants="$W/$base.grants.sql"; err="$W/$base.restore.err"
  rm -f "$f" "$neon" "$vm" "$grants" "$err" "$W/$base.dump.rc"

  # 1-3. Foto consistente no Neon: snapshot exportado, pg_dump da foto, impressões e GRANT na mesma transação.
  t0=$(date +%s)
  {
    printf '%s\n' "set idle_in_transaction_session_timeout = 0; set statement_timeout = 0;" "$AJUSTES"
    printf '%s\n' "begin isolation level repeatable read, read only;"
    printf '%s\n' "select pg_export_snapshot() as snap \\gset"
    printf '%s\n' "\\setenv F3_SNAP :snap"
    printf '%s\n' "\\! $B/pg_dump -Fc -Z 1 --snapshot=\"\$F3_SNAP\" -d 'service=neon_$base' -f '$f' && echo 0 > '$f.rc' || echo 1 > '$f.rc'"
    printf '%s\n' "\\o '$neon'" "$DIGITAIS" "\\o '$grants'" "$GERA_GRANTS" "\\o" "commit;"
  } | "$B/psql" -X -w -At -v ON_ERROR_STOP=1 -v dono="$dono" -d "service=neon_$base" >/dev/null 2>"$W/$base.neon.err"
  rc=$?
  t1=$(date +%s)
  out "neon_foto_segundos_$base=$((t1-t0))"
  if [ "$rc" != 0 ] || [ "$(cat "$f.rc" 2>/dev/null)" != 0 ]; then
    out "erro_$base=foto_neon_rc_${rc}_dump_$(cat "$f.rc" 2>/dev/null || echo x)"
    out "erro_detalhe_$base=$(grep -m1 -oE '(ERROR|FATAL|error):.*' "$W/$base.neon.err" | sed 's/[^A-Za-z0-9_.: -]//g' | tr ' ' '_' | cut -c1-80)"
    break
  fi
  rm -f "$W/$base.neon.err"
  out "dump_bytes_$base=$(stat -c %s "$f")"
  out "neon_tabelas_$base=$(grep -c '^tab:' "$neon")"
  out "neon_linhas_$base=$(awk -F'|' '/^tab:/{s+=$2} END{print s+0}' "$neon")"
  out "grants_$base=$(grep -c . "$grants")"

  # 4. Restauração em transação única: qualquer erro desfaz tudo e a base volta vazia.
  "$B/pg_restore" -l "$f" > "$W/$base.lista.tudo"
  grep -vE '^[0-9]+; [0-9]+ [0-9]+ (EXTENSION|COMMENT - EXTENSION) ' "$W/$base.lista.tudo" > "$W/$base.lista"
  out "toc_itens_$base=$(grep -cE '^[0-9]+;' "$W/$base.lista.tudo")"
  out "toc_extensoes_puladas_$base=$(grep -cE '^[0-9]+; [0-9]+ [0-9]+ (EXTENSION|COMMENT - EXTENSION) ' "$W/$base.lista.tudo")"
  rm -f "$W/$base.lista.tudo"
  [ -n "${F3_TESTE:-}" ] || chown postgres:postgres "$f" "$W/$base.lista"
  t0=$(date +%s)
  pg_l env PGOPTIONS="-c maintenance_work_mem=96MB -c synchronous_commit=off" "$B/pg_restore" --no-owner --no-privileges \
    --role="$dono" --single-transaction --exit-on-error -L "$W/$base.lista" -d "$db" "$f" 2>"$err"
  rc=$?
  t1=$(date +%s)
  out "restauracao_segundos_$base=$((t1-t0))"
  if [ "$rc" != 0 ]; then
    out "erro_$base=restauracao_rc_$rc"
    out "erro_detalhe_$base=$(grep -m1 -oE '(ERROR|error):.*' "$err" | sed 's/[^A-Za-z0-9_.: -]//g' | tr ' ' '_' | cut -c1-80)"
    break
  fi
  rm -f "$err" "$f" "$W/$base.lista"

  # 5. Permissões do diztudo_api, impressões na VM e comparação.
  t0=$(date +%s)
  psql_l -d "$db" -q -f - < "$grants" >/dev/null 2>"$err" || { out "erro_$base=grants"; out "erro_detalhe_$base=$(head -c 200 "$err" | sed 's/[^A-Za-z0-9_.: -]//g' | tr ' ' '_' | cut -c1-80)"; break; }
  rm -f "$err"
  psql_l -d "$db" -c "analyze" >/dev/null 2>&1
  { printf '%s\n' "$AJUSTES" "$DIGITAIS"; } | psql_l -d "$db" -q > "$vm" 2>"$err" || { out "erro_$base=digitais_vm"; break; }
  rm -f "$err"
  seq_total=0; seq_ok=0
  while read -r v; do seq_total=$((seq_total+1)); [ "$v" = t ] && seq_ok=$((seq_ok+1)); done < <(printf '%s\n' "$SEQUENCIAS" | psql_l -d "$db" -q)
  t1=$(date +%s)
  out "validacao_segundos_$base=$((t1-t0))"
  out "vm_tamanho_mib_$base=$(psql_l -d "$db" -c "select pg_database_size(current_database())/1048576")"
  out "vm_tabelas_$base=$(grep -c '^tab:' "$vm")"
  out "vm_linhas_$base=$(awk -F'|' '/^tab:/{s+=$2} END{print s+0}' "$vm")"
  difs_tab=$(diff <(grep -v '^mv:' "$neon") <(grep -v '^mv:' "$vm") | grep -c '^[<>]')
  difs_mv=$(diff <(grep '^mv:' "$neon") <(grep '^mv:' "$vm") | grep -c '^>')
  out "mviews_$base=$(grep -c '^mv:' "$neon")"
  out "mviews_diferentes_$base=$difs_mv"
  for cat in indices restricoes gatilhos funcoes visoes sequencias extensoes colunas acl_api; do
    a=$(grep "^esq:$cat|" "$neon" | cut -d'|' -f2); a=${a:-0}
    b=$(grep "^esq:$cat|" "$vm" | cut -d'|' -f2); b=${b:-0}
    out "${cat}_${base}=${a}_${b}"
  done
  diff <(grep -v '^mv:' "$neon") <(grep -v '^mv:' "$vm") | awk '/^[<>]/{split($2,p,"|"); print ($1=="<" ? "neon_" : "vm_") p[1]}' | head -6 | while read -r d; do out "diferenca_$base=$(limpa "$d")"; done
  out "sequencias_ok_$base=${seq_ok}_de_${seq_total}"
  out "divergencias_$base=$difs_tab"
  if [ "$difs_tab" = 0 ] && [ "$seq_ok" = "$seq_total" ]; then
    ok=$((ok+1)); out "ok_$base=1"
  else
    out "ok_$base=0"; break
  fi
  rm -f "$neon" "$vm" "$grants"
done
out "bases_ok=$ok"
out "bases_previstas=$(echo $ORDEM | wc -w)"
out "fim=$(date -u +%FT%TZ)"
