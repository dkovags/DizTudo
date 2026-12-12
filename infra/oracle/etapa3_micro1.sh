#!/bin/bash
# PD0031 – etapa 3 na micro-1 (aprovada pelo Diego no chat em 12/12/2026: "Sim, pode rodar").
# Roda como unidade systemd separada (diztudo-etapa3), para não depender da sessão SSH durante o dnf.
# Recebe no início M2 (IP privado da micro-2). Faz: swap extra de 2 GB, desliga o kdump e tira a reserva
# crashkernel do boot (o reinício é feito depois, pelo orquestrador), PHP CLI com as extensões que o
# backend usa, poppler-utils (pdftotext), git, cliente PostgreSQL 17 (PGDG), usuário de serviço diztudo
# sem login e teste TLS até a micro-2. Não grava senha, não carrega dados, não mexe no Neon nem no cPanel.
# Escreve o andamento em linhas chave=valor em $ST; a última é ETAPA3_FIM=<código>.
set -uo pipefail
export LC_ALL=C
D=/var/lib/diztudo-etapa3
ST=$D/status
LOG=/var/log/diztudo-etapa3.log
mkdir -p "$D"; chmod 700 "$D"; : > "$ST"; touch "$LOG"; chmod 600 "$LOG"
out() { printf '%s\n' "$*" >> "$ST"; }
fase() { out "PHASE=$1"; echo "== $1 $(date -u +%H:%M:%S)" >> "$LOG"; }
falha() { out "erro_fase=$1"; exit 1; }
trap 'out "ETAPA3_FIM=${rc:-1}"' EXIT
rc=1
INICIO=$(date +%s)

[[ "${M2:-}" =~ ^10\.[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}$ ]] || falha ip_micro2
. /etc/os-release
[[ "$VERSION_ID" =~ ^9\.[0-9]+$ ]] || falha os
if pgrep -x dnf >/dev/null || pgrep -x rpm >/dev/null; then falha pacotes_em_uso; fi

fase swap
swap=/swapfile-diztudo
if [[ ! -e "$swap" ]]; then
  dd if=/dev/zero of="$swap" bs=1M count=2048 status=none || falha swap
  chmod 600 "$swap"; mkswap "$swap" >> "$LOG" 2>&1 || falha swap
fi
[[ $(stat -c %a "$swap") == 600 ]] || falha swap_modo
swapon --noheadings --raw --show=NAME | grep -Fxq "$swap" || swapon "$swap" || falha swapon
awk -v p="$swap" '$1==p && $3=="swap"{f=1} END{exit !f}' /etc/fstab || printf '%s none swap defaults 0 0\n' "$swap" >> /etc/fstab
awk '/^SwapTotal:/{printf "swap_total_mib=%d\n",$2/1024}' /proc/meminfo >> "$ST"

fase kdump
stamp=/root/diztudo-etapa3-$(date +%Y%m%d%H%M%S); mkdir -p "$stamp"
cp -a /etc/default/grub /etc/kdump.conf "$stamp/" 2>/dev/null
grubby --info=ALL > "$stamp/grubby-antes.txt" 2>/dev/null
systemctl disable --now kdump.service >> "$LOG" 2>&1
if test -f /etc/kdump.conf; then
  sed -i -E '/^[[:space:]]*auto_reset_crashkernel[[:space:]]/d' /etc/kdump.conf
  printf 'auto_reset_crashkernel no\n' >> /etc/kdump.conf
fi
grubby --update-kernel=ALL --remove-args=crashkernel >> "$LOG" 2>&1
test -f /etc/default/grub && sed -i -E 's/[[:space:]]*crashkernel=[^[:space:]"]+//g' /etc/default/grub
out "grubby_crashkernel_restantes=$(grubby --info=ALL 2>/dev/null | grep -c 'crashkernel=')"
if systemctl is-enabled --quiet kdump.service 2>/dev/null; then out kdump_enabled=1; else out kdump_enabled=0; fi

# dnf só com os repositórios necessários, um download por vez, sem dependências fracas.
dnf_s() { dnf -qy --setopt=max_parallel_downloads=1 --setopt=install_weak_deps=False --setopt=timeout=30 --setopt=retries=2 "$@" >> "$LOG" 2>&1; }
OL="--disablerepo=* --enablerepo=ol9_baseos_latest --enablerepo=ol9_appstream"

fase php_modulo
stream=""
lista=$(dnf -q $OL module list php 2>>"$LOG" | awk '$1=="php"{print $2}')
for s in 8.3 8.2; do if grep -qx "$s" <<<"$lista"; then stream=$s; break; fi; done
[[ -n "$stream" ]] || falha php_stream
out "php_stream=$stream"
if ! grep -Eq "^stream[[:space:]]*=[[:space:]]*$stream[[:space:]]*$" /etc/dnf/modules.d/php.module 2>/dev/null; then
  dnf_s $OL module reset php || falha php_modulo_reset
  dnf_s $OL module enable "php:$stream" || falha php_modulo_enable
fi

fase pacotes_ol
dnf_s $OL install php-cli php-common php-mbstring php-pgsql php-pdo php-xml php-process php-intl \
  poppler-utils git-core || falha pacotes_ol
for extra in php-pecl-zip php-sodium; do
  if dnf_s $OL install "$extra"; then out "extra_${extra//-/_}=1"; else out "extra_${extra//-/_}=0"; fi
done

fase pgdg
if ! grep -Eq '^state[[:space:]]*=[[:space:]]*disabled[[:space:]]*$' /etc/dnf/modules.d/postgresql.module 2>/dev/null; then
  dnf_s $OL module disable postgresql || falha pg_modulo
fi
if ! rpm -q pgdg-redhat-repo >/dev/null 2>&1; then
  dnf_s --disablerepo='*' install https://download.postgresql.org/pub/repos/yum/reporpms/EL-9-x86_64/pgdg-redhat-repo-latest.noarch.rpm || falha pgdg_repo
fi
minor=${VERSION_ID#9.}
dnf_s --releasever-minor="$minor" $OL --enablerepo=pgdg-common --enablerepo=pgdg17 install postgresql17 || falha pg_cliente

fase usuario
if ! id diztudo >/dev/null 2>&1; then
  # Na 3ª rodada o useradd criou usuário e grupo mas não o diretório; o diretório é criado à parte abaixo.
  useradd --system --no-create-home --home-dir /srv/diztudo --shell /sbin/nologin --comment "DizTudo operarios" diztudo || falha usuario
fi
[[ "$(getent passwd diztudo | awk -F: '{print $6}')" == /srv/diztudo ]] || falha usuario_home
install -d -m 750 -o diztudo -g diztudo /srv/diztudo || falha usuario_dir
restorecon -R /srv/diztudo >/dev/null 2>&1 || true
out "usuario_dir=$(stat -c %a:%U /srv/diztudo 2>/dev/null)"
if [[ "$(getent passwd diztudo | awk -F: '{print $7}')" == /sbin/nologin ]]; then out usuario_sem_login=1; else out usuario_sem_login=0; fi
out "usuario_sudo=$(sudo -l -U diztudo 2>/dev/null | grep -c NOPASSWD)"

fase conferencia
out "php_versao=$(php -r 'echo PHP_VERSION;' 2>/dev/null | tr -c '0-9.\n' '_')"
mods=$(php -m 2>/dev/null | tr 'A-Z' 'a-z')
falt=""
for m in curl mbstring zlib pdo_pgsql pgsql dom posix intl openssl json ctype iconv; do grep -qx "$m" <<<"$mods" || falt="$falt,$m"; done
out "php_faltando=${falt#,}"
for m in zip sodium; do if grep -qx "$m" <<<"$mods"; then out "php_$m=1"; else out "php_$m=0"; fi; done
out "pdftotext_versao=$(pdftotext -v 2>&1 | awk 'NR==1{print $3}' | tr -c '0-9.\n' '_')"
out "git_versao=$(git --version 2>/dev/null | awk '{print $3}' | tr -c '0-9.\n' '_')"
out "psql_versao=$(/usr/pgsql-17/bin/psql --version 2>/dev/null | awk '{print $3}' | tr -c '0-9.\n' '_')"

fase micro2
if timeout 8 bash -c "exec 3<>/dev/tcp/$M2/5432" 2>/dev/null; then out micro2_tcp=1; else out micro2_tcp=0; fi
tls=$(timeout 20 openssl s_client -starttls postgres -connect "$M2:5432" -brief </dev/null 2>&1 | awk -F': ' '/^Protocol version/{print $2}' | tr -c 'A-Za-z0-9.\n' '_')
out "micro2_tls=${tls:-nenhum}"
# Sem senha de propósito: a resposta esperada é "senha exigida" (pg_hba aceitou origem e TLS),
# e não "no pg_hba.conf entry" (origem recusada).
msg=$(PGCONNECT_TIMEOUT=10 timeout 20 /usr/pgsql-17/bin/psql -X -w "host=$M2 port=5432 dbname=central user=diztudo_api sslmode=require" -c 'select 1' 2>&1)
if grep -q 'no password supplied' <<<"$msg"; then out micro2_hba=senha_exigida
elif grep -Eq 'no pg_hba.conf entry|pg_hba.conf rejects connection' <<<"$msg"; then out micro2_hba=recusada
else out micro2_hba=outro; fi
msg=$(PGCONNECT_TIMEOUT=10 timeout 20 /usr/pgsql-17/bin/psql -X -w "host=$M2 port=5432 dbname=central user=diztudo_api sslmode=disable" -c 'select 1' 2>&1)
if grep -Eq 'no pg_hba.conf entry|pg_hba.conf rejects connection' <<<"$msg"; then out micro2_sem_tls=recusada; else out micro2_sem_tls=outro; fi
out "selinux=$(getenforce)"
if systemctl is-active --quiet firewalld; then out firewalld_ativo=1; else out firewalld_ativo=0; fi
awk '/^MemTotal:/{printf "mem_total_mib=%d\n",$2/1024} /^MemAvailable:/{printf "ram_disponivel_mib=%d\n",$2/1024}' /proc/meminfo >> "$ST"
df -Pm / | awk 'NR==2{print "raiz_livre_mib=" $4}' >> "$ST"
journalctl -k -b --no-pager -q 2>/dev/null | awk 'tolower($0) ~ /out of memory|oom-kill|killed process/{n++} END{print "kernel_oom=" n+0}' >> "$ST"
# Só os encerramentos por falta de memória desde o início desta rodada (antes dela, o dnf-makecache automático já
# tinha sido encerrado duas vezes, sem relação com a etapa 3).
journalctl -k -b --no-pager -q --since "@$INICIO" 2>/dev/null | grep -c 'Out of memory: Killed process' | sed 's/^/kernel_oom_rodada=/' >> "$ST"
out ETAPA3_REMOTO_OK=1
rc=0
