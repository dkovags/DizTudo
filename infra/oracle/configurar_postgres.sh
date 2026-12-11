#!/usr/bin/env bash
# PD0031 - configuração inicial do PostgreSQL 17 já instalado na micro-2 (autorizada no chat em 11/12/2026).
# Pacotes conferidos em 48815273895 (rpm -V sem divergências, transações DNF concluídas). Não usa DNF,
# não consulta repositórios, não abre rede, não cria papéis nem bases. Fases initdb a verify idênticas ao
# instalar_postgres.sh revisado.
set -Eeuo pipefail
export LC_ALL=C
phase=preflight
trap 'printf "INSTALL_ERROR phase=%s line=%s code=%s\n" "$phase" "$LINENO" "$?"' ERR
[[ $(id -u) == 0 ]]
. /etc/os-release
[[ $ID == ol && $VERSION_ID == 9* && $(uname -m) == x86_64 ]]
exec 9>/run/lock/diztudo-postgres17.lock
flock -n 9
data=/var/lib/pgsql/17/data
managed="$data/diztudo-local.conf"
log=/var/log/diztudo-postgres17-install.log
touch "$log"
chmod 600 "$log"
printf 'PHASE=%s\n' "$phase"
# Não adotar silenciosamente um cluster pré-existente que não seja nosso.
if [[ -e "$data/PG_VERSION" ]]; then
    [[ $(cat "$data/PG_VERSION") == 17 && -f "$managed" ]]
fi
if [[ -d "$data" && ! -e "$data/PG_VERSION" ]]; then
    [[ -z $(ls -A "$data") ]]
fi
command -v openssl >/dev/null
if pgrep -x dnf >/dev/null || pgrep -x rpm >/dev/null; then echo PACKAGE_MANAGER_BUSY; exit 1; fi
for p in postgresql17 postgresql17-libs postgresql17-server postgresql17-contrib; do rpm -q "$p" >/dev/null; done
printf 'rpm_read_ok=1\n'
test -x /usr/pgsql-17/bin/postgresql-17-setup
# Sem DNF a memória necessária é pequena; exigir folga somada de RAM e swap.
awk '/^MemTotal:/{printf "mem_total_mib=%d\n",$2/1024} /^MemAvailable:/{a=$2; printf "ram_available_mib=%d\n",$2/1024} /^SwapFree:/{s=$2; printf "swap_free_mib=%d\n",$2/1024} END{if(a<100*1024 || a+s<1024*1024) exit 1}' /proc/meminfo
phase=initdb
printf 'PHASE=%s\n' "$phase"
if [[ ! -f "$data/PG_VERSION" ]]; then
    /usr/pgsql-17/bin/postgresql-17-setup initdb >>"$log" 2>&1
    # Marcar o cluster recém-inicializado antes de qualquer configuração.
    install -o postgres -g postgres -m 600 /dev/null "$managed"
fi
[[ $(cat "$data/PG_VERSION") == 17 ]]
phase=tls
printf 'PHASE=%s\n' "$phase"
if [[ ! -e "$data/server.key" && ! -e "$data/server.crt" ]]; then
    (umask 077; openssl req -new -x509 -nodes -newkey rsa:3072 -sha256 -days 365 \
        -subj /CN=diztudo-micro-2 -keyout "$data/server.key" -out "$data/server.crt" >>"$log" 2>&1)
fi
[[ -f "$data/server.key" && -f "$data/server.crt" ]]
chown postgres:postgres "$data/server.key" "$data/server.crt"
chmod 600 "$data/server.key"
chmod 644 "$data/server.crt"
phase=config
printf 'PHASE=%s\n' "$phase"
# Somente loopback até confirmação específica da rede cPanel; HBA rejeita TCP.
cat > "$managed" <<'CONF'
listen_addresses = 'localhost'
ssl = on
ssl_cert_file = 'server.crt'
ssl_key_file = 'server.key'
password_encryption = 'scram-sha-256'
shared_buffers = 128MB
work_mem = 1MB
maintenance_work_mem = 32MB
max_connections = 15
CONF
chown postgres:postgres "$managed"
chmod 600 "$managed"
if ! grep -Fxq "include = 'diztudo-local.conf'" "$data/postgresql.conf"; then
    printf "\ninclude = 'diztudo-local.conf'\n" >>"$data/postgresql.conf"
fi
# Nunca abrir acesso remoto antes do passo de rede. Não criar papéis nem bases.
if [[ ! -f "$data/pg_hba.conf.diztudo-original" ]]; then
    cp -a "$data/pg_hba.conf" "$data/pg_hba.conf.diztudo-original"
fi
cat > "$data/pg_hba.conf" <<'HBA'
local all all peer
host all all 0.0.0.0/0 reject
host all all ::/0 reject
HBA
chown postgres:postgres "$data/pg_hba.conf"
chmod 600 "$data/pg_hba.conf"
restorecon -RF "$data" >>"$log" 2>&1
phase=start
printf 'PHASE=%s\n' "$phase"
systemctl enable postgresql-17 >>"$log" 2>&1
systemctl restart postgresql-17 >>"$log" 2>&1
phase=verify
printf 'PHASE=%s\n' "$phase"
systemctl is-active --quiet postgresql-17
systemctl is-enabled --quiet postgresql-17
printf 'service_active=1\nservice_enabled=1\n'
psql_local() { runuser -u postgres -- /usr/pgsql-17/bin/psql -X -w -At -v ON_ERROR_STOP=1 -d postgres "$@"; }
psql_local -c "select 'server_version='||current_setting('server_version');"
psql_local -c "select name||'='||setting||coalesce(unit,'') from pg_settings where name in ('ssl','password_encryption','shared_buffers','work_mem','maintenance_work_mem','max_connections','listen_addresses') order by name;"
[[ $(psql_local -c "select current_setting('ssl')='on' and current_setting('listen_addresses')='localhost' and current_setting('password_encryption')='scram-sha-256' and current_setting('max_connections')='15' and current_setting('shared_buffers')='128MB' and current_setting('work_mem')='1MB' and current_setting('maintenance_work_mem')='32MB';") == t ]]
[[ $(psql_local -c "select count(*) from pg_hba_file_rules where error is not null;") == 0 ]]
[[ $(psql_local -c "select count(*) from pg_available_extensions where name='pg_trgm';") == 1 ]]
printf 'pg_trgm_available=1\nhba_errors=0\n'
printf 'selinux=%s\n' "$(getenforce)"
# Não abrir firewall nem alterar OCI. Verificar que não há listener fora do loopback.
ss -H -ltn 'sport = :5432' | awk '$4 !~ /^(127\.0\.0\.1|\[::1\]):5432$/ {bad=1} END {exit bad || NR==0}'
printf 'loopback_only=1\nINSTALL_CONFIRMED\n'
