# PD0031 - F1 na micro-2 (aprovada pelo Diego no chat em 11/12/2026: "F1 e tirar o kdump").
# Recebe no início, pelo stdin do SSH, CPANEL_IP, PRIVATE_IP e PAR_URL (vazio se já instalado).
# Faz: firewalld só para o IP do cPanel, papéis e 7 bases vazias, hostssl no pg_hba, listen no IP
# privado, effective_cache_size, backup diário para o Object Storage e teste de restauração mensal.
# Nunca imprime senha nem o endereço pré-autenticado. Não mexe em micro-1, Neon, cPanel ou dados.
set -euo pipefail
export LC_ALL=C
umask 077
echo DIAG_BEGIN
[[ "$CPANEL_IP" =~ ^[0-9]{1,3}(\.[0-9]{1,3}){3}$ ]] || { echo "::erro_ip_cpanel"; exit 2; }
[[ "$PRIVATE_IP" =~ ^10\.[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}$|^172\.|^192\.168\. ]] || { echo "::erro_ip_privado"; exit 2; }
ip -4 -o addr show | grep -qw "$PRIVATE_IP" || { echo "::ip_privado_ausente_na_vm"; exit 2; }
data=/var/lib/pgsql/17/data
cfgdir=/etc/diztudo
bkdir=/var/lib/diztudo-backup
DBS="central q_fcc q_grupo_a q_grupo_b q_cebraspe q_cebraspe_antigas q_fgv"
psql_local() { runuser -u postgres -- /usr/pgsql-17/bin/psql -X -w -At -v ON_ERROR_STOP=1 "$@"; }
stamp=$(date +%Y%m%d%H%M%S)

phase=firewall; echo "PHASE=$phase"
systemctl is-active --quiet firewalld || { echo "::firewalld_inativo"; exit 3; }
rule="rule family=\"ipv4\" source address=\"$CPANEL_IP/32\" port port=\"5432\" protocol=\"tcp\" accept"
firewall-cmd --permanent --add-rich-rule="$rule" >/dev/null 2>&1
firewall-cmd --reload >/dev/null
firewall-cmd --query-rich-rule="$rule" >/dev/null && echo firewall_regra_cpanel=1
if firewall-cmd --list-ports | grep -qw 5432/tcp || firewall-cmd --list-services | grep -qw postgresql; then echo firewall_5432_aberta_geral=1; exit 3; else echo firewall_5432_aberta_geral=0; fi
echo "firewall_regras_5432=$(firewall-cmd --list-rich-rules | grep -c 'port="5432"')"

phase=credenciais; echo "PHASE=$phase"
install -d -m 700 -o root -g root "$cfgdir"
cred="$cfgdir/pg-credenciais.env"
touch "$cred"; chmod 600 "$cred"; chown root:root "$cred"
roles="diztudo_api"; for d in $DBS; do roles="$roles dono_$d"; done
for r in $roles; do
  key="PG_SENHA_$(echo "$r" | tr a-z A-Z)"
  if ! grep -q "^$key=" "$cred"; then
    printf '%s=%s\n' "$key" "$(openssl rand -base64 48 | tr -dc 'A-Za-z0-9' | head -c 40)" >> "$cred"
  fi
done
echo "credenciais_guardadas=$(grep -c '^PG_SENHA_' "$cred")"
echo "credenciais_modo=$(stat -c %a "$cred")"

phase=papeis; echo "PHASE=$phase"
sqlf=$(mktemp /root/diztudo-f1-XXXXXX.sql)
trap 'rm -f "$sqlf"' EXIT
{
  echo "select 'create role diztudo_donos nologin' where not exists (select 1 from pg_roles where rolname='diztudo_donos') \\gexec"
  for r in $roles; do
    key="PG_SENHA_$(echo "$r" | tr a-z A-Z)"
    pw=$(grep "^$key=" "$cred" | cut -d= -f2-)
    echo "select 'create role $r login' where not exists (select 1 from pg_roles where rolname='$r') \\gexec"
    echo "alter role $r with login nosuperuser nocreatedb nocreaterole noreplication password '$pw';"
  done
  echo "alter role diztudo_api connection limit 10;"
  for d in $DBS; do
    echo "alter role dono_$d connection limit 2;"
    echo "grant diztudo_donos to dono_$d;"
  done
} > "$sqlf"
psql_local -d postgres -q < "$sqlf" >/dev/null
rm -f "$sqlf"
echo "papeis_login=$(psql_local -d postgres -c "select count(*) from pg_roles where rolcanlogin and (rolname='diztudo_api' or rolname like 'dono\_%')")"
echo "papeis_scram=$(psql_local -d postgres -c "select count(*) from pg_authid where (rolname='diztudo_api' or rolname like 'dono\_%') and rolpassword like 'SCRAM-SHA-256\$%'")"

phase=bases; echo "PHASE=$phase"
for d in $DBS; do
  printf '%s\n' "select format('create database %I owner %I template template0 encoding %L locale %L locale_provider builtin builtin_locale %L', '$d', 'dono_$d', 'UTF8', 'C.UTF-8', 'C.UTF-8') where not exists (select 1 from pg_database where datname='$d') \\gexec" | psql_local -d postgres -q >/dev/null
  psql_local -d postgres -c "revoke all on database $d from public; grant connect, temporary on database $d to dono_$d; grant connect on database $d to diztudo_api;" >/dev/null
  if [[ "$d" == q_* ]]; then psql_local -d "$d" -c "create extension if not exists pg_trgm with schema public;" >/dev/null; fi
done
echo "bases_criadas=$(psql_local -d postgres -c "select count(*) from pg_database where datname in ('central','q_fcc','q_grupo_a','q_grupo_b','q_cebraspe','q_cebraspe_antigas','q_fgv')")"
echo "bases_locale_ok=$(psql_local -d postgres -c "select count(*) from pg_database where datname in ('central','q_fcc','q_grupo_a','q_grupo_b','q_cebraspe','q_cebraspe_antigas','q_fgv') and datlocprovider='b' and datlocale='C.UTF-8' and pg_encoding_to_char(encoding)='UTF8'")"
n=0; for d in $DBS; do [[ "$d" == q_* ]] && n=$((n+$(psql_local -d "$d" -c "select count(*) from pg_extension where extname='pg_trgm'"))); done; echo "pg_trgm_bases=$n"
echo "bases_tabelas_usuario=$(for d in $DBS; do psql_local -d "$d" -c "select count(*) from pg_class c join pg_namespace n on n.oid=c.relnamespace where c.relkind='r' and n.nspname not in ('pg_catalog','information_schema')"; done | awk '{s+=$1} END{print s+0}')"

phase=config; echo "PHASE=$phase"
cp -a "$data/diztudo-local.conf" "$data/diztudo-local.conf.antes-f1-$stamp"
cp -a "$data/pg_hba.conf" "$data/pg_hba.conf.antes-f1-$stamp"
cat > "$data/diztudo-local.conf" <<CONF
listen_addresses = 'localhost,$PRIVATE_IP'
ssl = on
ssl_cert_file = 'server.crt'
ssl_key_file = 'server.key'
ssl_min_protocol_version = 'TLSv1.2'
password_encryption = 'scram-sha-256'
shared_buffers = 128MB
work_mem = 1MB
maintenance_work_mem = 32MB
max_connections = 15
effective_cache_size = 384MB
CONF
cat > "$data/pg_hba.conf" <<HBA
local all all peer
hostssl central,q_fcc,q_grupo_a,q_grupo_b,q_cebraspe,q_cebraspe_antigas,q_fgv diztudo_api,+diztudo_donos $CPANEL_IP/32 scram-sha-256
host all all 0.0.0.0/0 reject
host all all ::/0 reject
HBA
chown postgres:postgres "$data/diztudo-local.conf" "$data/pg_hba.conf"
chmod 600 "$data/diztudo-local.conf" "$data/pg_hba.conf"
restorecon -RF "$data" >/dev/null 2>&1
systemctl restart postgresql-17
for i in $(seq 1 30); do psql_local -d postgres -c 'select 1' >/dev/null 2>&1 && break; sleep 2; done
systemctl is-active --quiet postgresql-17 && echo service_active=1
psql_local -d postgres -c "select 'param_'||name||'='||replace(current_setting(name),', ',',') from pg_settings where name in ('ssl','password_encryption','shared_buffers','work_mem','maintenance_work_mem','max_connections','effective_cache_size','ssl_min_protocol_version') order by name;"
psql_local -d postgres -c "select 'listen_inclui_privado='||(current_setting('listen_addresses') like '%$PRIVATE_IP%')::int"
echo "hba_erros=$(psql_local -d postgres -c "select count(*) from pg_hba_file_rules where error is not null")"
echo "hba_hostssl_cpanel=$(psql_local -d postgres -c "select count(*) from pg_hba_file_rules where type='hostssl' and address='$CPANEL_IP' and netmask='255.255.255.255' and auth_method='scram-sha-256'")"
echo "hba_aceita_outros=$(psql_local -d postgres -c "select count(*) from pg_hba_file_rules where type like 'host%' and auth_method<>'reject' and address is distinct from '$CPANEL_IP'")"
ss -H -ltn 'sport = :5432' | awk -v p="$PRIVATE_IP" '{a=$4} a ~ "^"p":5432$"{pv++} a ~ /^(127\.0\.0\.1|\[::1\]):5432$/{lo++} END{print "listeners_privado=" pv+0; print "listeners_loopback=" lo+0; print "listeners_total=" NR}'
# Teste negativo: conexão TLS pelo IP privado (origem diferente do cPanel) tem de ser recusada pelo pg_hba.
pw=$(grep '^PG_SENHA_DIZTUDO_API=' "$cred" | cut -d= -f2-)
if PGPASSWORD="$pw" PGSSLMODE=require timeout 15 /usr/pgsql-17/bin/psql -X -w -At -h "$PRIVATE_IP" -U diztudo_api -d central -c 'select 1' >/dev/null 2>&1; then echo tcp_origem_nao_cpanel_recusada=0; else echo tcp_origem_nao_cpanel_recusada=1; fi
unset pw

phase=backup; echo "PHASE=$phase"
install -d -m 700 -o postgres -g postgres "$bkdir"
par="$cfgdir/backup-par"
if [[ -n "${PAR_URL:-}" ]]; then
  [[ "$PAR_URL" =~ ^https://(objectstorage\.sa-saopaulo-1\.oraclecloud\.com|[a-z0-9]+\.objectstorage\.sa-saopaulo-1\.oci\.customer-oci\.com)/p/[^[:space:]]+/o/$ ]] || { echo "::par_formato"; exit 4; }
  printf '%s\n' "$PAR_URL" > "$par"; chmod 600 "$par"; chown root:root "$par"
fi
unset PAR_URL
test -s "$par" || { echo "::par_ausente"; exit 4; }
echo "par_modo=$(stat -c %a "$par")"
cat > /usr/local/sbin/diztudo-backup-pg <<'SH'
#!/bin/bash
# PD0031: pg_dump -Fc diário de cada base para o Object Storage (7 diárias por dia da semana, 4 semanais).
set -uo pipefail
export LC_ALL=C
umask 077
dir=/var/lib/diztudo-backup; par=$(cat /etc/diztudo/backup-par)
status="$dir/ultimo-backup.status"; tmp="$status.tmp"
DBS="central q_fcc q_grupo_a q_grupo_b q_cebraspe q_cebraspe_antigas q_fgv"
dia=$(TZ=America/Sao_Paulo date +%u); semana=$(( 10#$(TZ=America/Sao_Paulo date +%V) % 4 ))
printf 'inicio=%s\n' "$(date -u +%FT%TZ)" > "$tmp"; ok=0; falhas=0
for d in $DBS; do
  f="$dir/$d.dump"
  if runuser -u postgres -- nice -n 10 /usr/pgsql-17/bin/pg_dump -Fc -d "$d" -f "$f.parcial" && mv -f "$f.parcial" "$f" \
     && printf 'url = "%sdiario/%s/d%s.dump"\n' "$par" "$d" "$dia" | curl -sS --fail --retry 3 --max-time 3600 -K - -T "$f" -o /dev/null 2>/dev/null; then
    if [ "$dia" = 7 ]; then printf 'url = "%ssemanal/%s/s%s.dump"\n' "$par" "$d" "$semana" | curl -sS --fail --retry 3 --max-time 3600 -K - -T "$f" -o /dev/null 2>/dev/null || { falhas=$((falhas+1)); continue; }; fi
    ok=$((ok+1)); printf 'objeto_%s=diario/%s/d%s.dump\ntamanho_%s=%s\n' "$d" "$d" "$dia" "$d" "$(stat -c %s "$f")" >> "$tmp"
  else falhas=$((falhas+1)); printf 'falha_%s=1\n' "$d" >> "$tmp"; rm -f "$f.parcial"; fi
done
printf 'fim=%s\nbases_ok=%s\nfalhas=%s\n' "$(date -u +%FT%TZ)" "$ok" "$falhas" >> "$tmp"
mv -f "$tmp" "$status"
[ "$falhas" = 0 ]
SH
cat > /usr/local/sbin/diztudo-teste-restauracao <<'SH'
#!/bin/bash
# PD0031: baixa a cópia diária mais recente de cada base do Object Storage e restaura numa base temporária.
set -uo pipefail
export LC_ALL=C
umask 077
dir=/var/lib/diztudo-backup; par=$(cat /etc/diztudo/backup-par); src="$dir/ultimo-backup.status"
status="$dir/ultimo-teste-restauracao.status"; tmp="$status.tmp"
psql_l() { runuser -u postgres -- /usr/pgsql-17/bin/psql -X -w -At -v ON_ERROR_STOP=1 "$@"; }
printf 'inicio=%s\n' "$(date -u +%FT%TZ)" > "$tmp"; ok=0; falhas=0
for d in central q_fcc q_grupo_a q_grupo_b q_cebraspe q_cebraspe_antigas q_fgv; do
  obj=$(grep "^objeto_$d=" "$src" 2>/dev/null | cut -d= -f2)
  f="$dir/teste-$d.dump"; t="diztudo_teste_restauracao"
  if [ -n "$obj" ] && printf 'url = "%s%s"\n' "$par" "$obj" | curl -sS --fail --retry 3 --max-time 3600 -K - -o "$f" 2>/dev/null; then
    chown postgres:postgres "$f"
    toc=$(runuser -u postgres -- /usr/pgsql-17/bin/pg_restore -l "$f" 2>/dev/null | grep -c ' TABLE DATA ' || true)
    psql_l -d postgres -c "drop database if exists $t" >/dev/null 2>&1
    if psql_l -d postgres -c "create database $t template template0 encoding 'UTF8' locale 'C.UTF-8' locale_provider builtin builtin_locale 'C.UTF-8'" >/dev/null \
       && runuser -u postgres -- nice -n 10 /usr/pgsql-17/bin/pg_restore --no-owner --no-privileges --exit-on-error -d "$t" "$f" 2>/dev/null; then
      n=$(psql_l -d "$t" -c "select count(*) from pg_class c join pg_namespace s on s.oid=c.relnamespace where c.relkind in ('r','p') and s.nspname not in ('pg_catalog','information_schema')")
      if [ "$n" -ge "$toc" ]; then ok=$((ok+1)); printf 'restaurada_%s=1\ntabelas_%s=%s\n' "$d" "$d" "$n" >> "$tmp"; else falhas=$((falhas+1)); printf 'divergente_%s=1\n' "$d" >> "$tmp"; fi
    else falhas=$((falhas+1)); printf 'falha_restauracao_%s=1\n' "$d" >> "$tmp"; fi
    psql_l -d postgres -c "drop database if exists $t" >/dev/null 2>&1
  else falhas=$((falhas+1)); printf 'falha_download_%s=1\n' "$d" >> "$tmp"; fi
  rm -f "$f"
done
printf 'fim=%s\nbases_ok=%s\nfalhas=%s\n' "$(date -u +%FT%TZ)" "$ok" "$falhas" >> "$tmp"
mv -f "$tmp" "$status"
[ "$falhas" = 0 ]
SH
chmod 700 /usr/local/sbin/diztudo-backup-pg /usr/local/sbin/diztudo-teste-restauracao
cat > /etc/systemd/system/diztudo-backup-pg.service <<'U'
[Unit]
Description=DizTudo - backup diario do PostgreSQL para o Object Storage
After=postgresql-17.service network-online.target
Wants=network-online.target
[Service]
Type=oneshot
ExecStart=/usr/local/sbin/diztudo-backup-pg
Nice=10
IOSchedulingClass=idle
U
cat > /etc/systemd/system/diztudo-backup-pg.timer <<'U'
[Unit]
Description=DizTudo - backup diario as 03:30 (Brasilia)
[Timer]
OnCalendar=*-*-* 03:30:00 America/Sao_Paulo
Persistent=true
RandomizedDelaySec=120
[Install]
WantedBy=timers.target
U
cat > /etc/systemd/system/diztudo-teste-restauracao.service <<'U'
[Unit]
Description=DizTudo - teste de restauracao do backup do PostgreSQL
After=postgresql-17.service network-online.target diztudo-backup-pg.service
Wants=network-online.target
[Service]
Type=oneshot
ExecStart=/usr/local/sbin/diztudo-teste-restauracao
Nice=10
IOSchedulingClass=idle
U
cat > /etc/systemd/system/diztudo-teste-restauracao.timer <<'U'
[Unit]
Description=DizTudo - teste de restauracao no primeiro domingo do mes, 05:00 (Brasilia)
[Timer]
OnCalendar=Sun *-*-01..07 05:00:00 America/Sao_Paulo
Persistent=true
[Install]
WantedBy=timers.target
U
restorecon -F /usr/local/sbin/diztudo-backup-pg /usr/local/sbin/diztudo-teste-restauracao /etc/systemd/system/diztudo-*.service /etc/systemd/system/diztudo-*.timer >/dev/null 2>&1 || true
systemctl daemon-reload
systemctl enable --now diztudo-backup-pg.timer diztudo-teste-restauracao.timer >/dev/null 2>&1
systemctl is-enabled --quiet diztudo-backup-pg.timer && echo timer_backup=1
systemctl is-enabled --quiet diztudo-teste-restauracao.timer && echo timer_restauracao=1

phase=backup_agora; echo "PHASE=$phase"
if systemctl start diztudo-backup-pg.service; then echo backup_rc=0; else echo backup_rc=1; fi
grep -E '^(bases_ok|falhas|tamanho_[a-z_]+)=' "$bkdir/ultimo-backup.status" | sed 's/^/backup_/'
phase=restauracao_agora; echo "PHASE=$phase"
if systemctl start diztudo-teste-restauracao.service; then echo restauracao_rc=0; else echo restauracao_rc=1; fi
grep -E '^(bases_ok|falhas|tabelas_[a-z_]+|falha_[a-z_]+|divergente_[a-z_]+)=' "$bkdir/ultimo-teste-restauracao.status" | sed 's/^/restauracao_/'
awk '/^MemTotal:/{printf "mem_total_mib=%d\n",$2/1024} /^MemAvailable:/{printf "ram_available_mib=%d\n",$2/1024}' /proc/meminfo
df -BM --output=avail / | awk 'NR==2{gsub(/M/,"");print "root_free_mib="$1}'
echo "selinux=$(getenforce)"
echo F1_REMOTO_OK=1
echo DIAG_END
