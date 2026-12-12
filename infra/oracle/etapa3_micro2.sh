#!/bin/bash
# PD0031 – etapa 3, parte da micro-2: aceitar a micro-1 pelo IP privado (aprovado pelo Diego no chat em
# 12/12/2026). Recebe no início M1 (IP privado da micro-1). Acrescenta uma regra do firewalld só para esse
# IP na porta 5432 e uma linha hostssl com SCRAM no pg_hba (mesmas bases e papéis do cPanel), antes das
# linhas de recusa, com cópia do arquivo; recarrega o PostgreSQL sem reiniciar. Não mexe em dados, senhas,
# na regra do cPanel nem no Neon.
set -euo pipefail
export LC_ALL=C
echo DIAG_BEGIN
[[ "${M1:-}" =~ ^10\.[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}$ ]] || { echo "::erro_ip_micro1"; exit 2; }
data=/var/lib/pgsql/17/data
psql_local() { runuser -u postgres -- /usr/pgsql-17/bin/psql -X -w -At "$@"; }
systemctl is-active --quiet postgresql-17
systemctl is-active --quiet firewalld

echo PHASE=firewall
rule="rule family=\"ipv4\" source address=\"$M1/32\" port port=\"5432\" protocol=\"tcp\" accept"
firewall-cmd --permanent --add-rich-rule="$rule" >/dev/null 2>&1 || true
firewall-cmd --reload >/dev/null
firewall-cmd --query-rich-rule="$rule" >/dev/null && echo firewall_regra_micro1=1
if firewall-cmd --list-ports | grep -qw 5432/tcp || firewall-cmd --list-services | grep -qw postgresql; then echo firewall_5432_aberta_geral=1; exit 3; else echo firewall_5432_aberta_geral=0; fi
echo "firewall_regras_5432=$(firewall-cmd --list-rich-rules | grep -c 'port="5432"')"

echo PHASE=pg_hba
linha="hostssl central,q_fcc,q_grupo_a,q_grupo_b,q_cebraspe,q_cebraspe_antigas,q_fgv diztudo_api,+diztudo_donos $M1/32 scram-sha-256"
if ! grep -Fxq "$linha" "$data/pg_hba.conf"; then
  cp -a "$data/pg_hba.conf" "$data/pg_hba.conf.antes-micro1-$(date +%Y%m%d%H%M%S)"
  novo=$(mktemp "$data/pg_hba.novo.XXXXXX")
  awk -v l="$linha" '!f && $1=="host" && $2=="all" && $3=="all" && $5=="reject"{print l; f=1} {print} END{if(!f) exit 1}' "$data/pg_hba.conf" > "$novo"
  chown postgres:postgres "$novo"; chmod 600 "$novo"
  mv -f "$novo" "$data/pg_hba.conf"
  restorecon -F "$data/pg_hba.conf" >/dev/null 2>&1 || true
fi
echo "hba_linha_micro1=$(grep -Fxc "$linha" "$data/pg_hba.conf")"
systemctl reload postgresql-17
sleep 3
echo "hba_erros=$(psql_local -d postgres -c "select count(*) from pg_hba_file_rules where error is not null")"
echo "hba_hostssl_micro1=$(psql_local -d postgres -c "select count(*) from pg_hba_file_rules where type='hostssl' and address='$M1' and netmask='255.255.255.255' and auth_method='scram-sha-256'")"
echo "hba_regras_aceitam=$(psql_local -d postgres -c "select count(*) from pg_hba_file_rules where type like 'host%' and auth_method<>'reject'")"
echo "hba_recusa_final=$(psql_local -d postgres -c "select count(*) from pg_hba_file_rules where type='host' and auth_method='reject'")"
if systemctl is-active --quiet postgresql-17; then echo service_active=1; else echo service_active=0; fi
echo "selinux=$(getenforce)"
echo ETAPA3_MICRO2_OK=1
echo DIAG_END
