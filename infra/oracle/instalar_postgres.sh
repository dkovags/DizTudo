#!/usr/bin/env bash
# PD0031 - instalação local da micro-2, sem abertura de rede, sem carga de dados.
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
swap=/var/lib/diztudo-pg17.swap
# Não adotar silenciosamente um cluster pré-existente que não seja nosso.
if [[ -e "$data/PG_VERSION" ]]; then
    [[ $(cat "$data/PG_VERSION") == 17 && -f "$managed" ]]
fi
if [[ -d "$data" && ! -e "$data/PG_VERSION" ]]; then
    [[ -z $(ls -A "$data") ]]
fi
command -v openssl >/dev/null
# Abortar antes de alterar pacotes se a VM ainda estiver pressionada.
awk '/^MemAvailable:/{printf "ram_available_mib=%d\n",$2/1024; if($2<300*1024) exit 1}' /proc/meminfo
if pgrep -x dnf >/dev/null || pgrep -x rpm >/dev/null; then echo PACKAGE_MANAGER_BUSY; exit 1; fi
rpm -qa >/dev/null
printf 'rpm_read_ok=1\n'
curl -fsSI --connect-timeout 10 --max-time 30 https://download.postgresql.org/ >/dev/null
phase=swap
printf 'PHASE=%s\n' "$phase"
# Somar swap existente e criar somente o complemento, sem remover swap anterior.
current=$(awk '/^SwapTotal:/{print int($2/1024)}' /proc/meminfo)
if [[ ! -e "$swap" && $current -lt 2048 ]]; then
    extra=$((2048-current+16))
    free=$(df -BM --output=avail /var/lib | awk 'NR==2 {gsub(/M/,"");print $1}')
    [[ $free -ge $((extra+4096)) ]]
    (umask 077; fallocate -l "$((extra))M" "$swap")
    chmod 600 "$swap"
    mkswap "$swap" >/dev/null
fi
if [[ -e "$swap" ]]; then
    [[ -f "$swap" && ! -L "$swap" && $(stat -c %a "$swap") == 600 ]]
    [[ $(blkid -p -s TYPE -o value "$swap") == swap ]]
    if ! swapon --noheadings --raw --show=NAME | grep -Fxq "$swap"; then swapon "$swap"; fi
    if ! awk -v p="$swap" '$1==p && $3=="swap"{found=1} END{exit !found}' /etc/fstab; then
        printf '%s none swap defaults 0 0\n' "$swap" >> /etc/fstab
    fi
fi
awk '/^SwapTotal:/{printf "swap_mib=%d\n",$2/1024; if($2<2048*1024) exit 1}' /proc/meminfo
phase=packages
printf 'PHASE=%s\n' "$phase"
# Reduzir concorrência do dnf; erros ficam no log administrativo local.
log=/var/log/diztudo-postgres17-install.log
touch "$log"
chmod 600 "$log"
dnf_safe() { dnf -qy --setopt=max_parallel_downloads=1 --setopt=install_weak_deps=False --setopt=timeout=30 --setopt=retries=2 "$@"; }
printf 'PHASE=module\n'
phase=module
if ! grep -Eq '^state[[:space:]]*=[[:space:]]*disabled[[:space:]]*
phase=repo
printf 'PHASE=repo\n'
if ! rpm -q pgdg-redhat-repo >/dev/null 2>&1; then
    dnf_safe --disablerepo='*' install https://download.postgresql.org/pub/repos/yum/reporpms/EL-9-x86_64/pgdg-redhat-repo-latest.noarch.rpm >>"$log" 2>&1
fi
# PGDG 42.0-69+: Oracle Linux omite releasever_minor; use VERSION_ID real.
# Referência: https://yum.postgresql.org/news/repo-rpms-follow-os-minor-version/
phase=pgdg_metadata
printf 'PHASE=pgdg_metadata\n'
[[ "$VERSION_ID" =~ ^9\.[0-9]+$ ]]
minor=${VERSION_ID#9.}
for component in common 17; do
    url="https://download.postgresql.org/pub/repos/yum/$component/redhat/rhel-$VERSION_ID-x86_64/repodata/repomd.xml"
    curl -fsS --connect-timeout 10 --max-time 30 "$url" -o /dev/null
    printf 'pgdg_metadata_%s=1\n' "$component"
done
phase=pgdg_packages
printf 'PHASE=pgdg_packages\n'
dnf_safe --releasever-minor="$minor" --setopt=pgdg-common.skip_if_unavailable=False --setopt=pgdg17.skip_if_unavailable=False --disablerepo='*' --enablerepo=ol9_baseos_latest --enablerepo=ol9_appstream --enablerepo=pgdg-common --enablerepo=pgdg17 install postgresql17-server postgresql17-contrib >>"$log" 2>&1
rpm -q postgresql17-server postgresql17-contrib --qf '%{NAME}=%{VERSION}\n'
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
 /etc/dnf/modules.d/postgresql.module 2>/dev/null; then
    dnf_safe --disablerepo='*' --enablerepo=ol9_appstream module disable postgresql >>"$log" 2>&1
fi
phase=repo
printf 'PHASE=repo\n'
if ! rpm -q pgdg-redhat-repo >/dev/null 2>&1; then
    dnf_safe --disablerepo='*' install https://download.postgresql.org/pub/repos/yum/reporpms/EL-9-x86_64/pgdg-redhat-repo-latest.noarch.rpm >>"$log" 2>&1
fi
phase=pgdg_packages
printf 'PHASE=pgdg_packages\n'
dnf_safe --disablerepo='*' --enablerepo=ol9_baseos_latest --enablerepo=ol9_appstream --enablerepo=pgdg-common --enablerepo=pgdg17 install postgresql17-server postgresql17-contrib >>"$log" 2>&1
rpm -q postgresql17-server postgresql17-contrib --qf '%{NAME}=%{VERSION}\n'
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
