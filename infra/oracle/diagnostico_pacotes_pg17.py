"""PD0031: diagnóstico somente leitura da integridade dos pacotes PostgreSQL 17 na micro-2.

Após o reinício de 11/12, rpm -q indicou server e contrib instalados, mas a tarefa v3 parou na fase
pgdg_packages e rpm -qa não respondeu em 10 s. Este diagnóstico verifica base RPM, histórico DNF,
arquivos dos pacotes e uso de memória, sem instalar, remover ou configurar nada.
"""
import ipaddress
import os
from pathlib import Path
import re
import socket
import subprocess
import sys
import tempfile

import oci
from diagnostico_recuperacao_pg17 import require, all_rows, allows_ssh, NAME, ROOT

EXPECTED_FP = "SHA256:jQJUpNwxCy0HiZ5Robf8u9z1fkZCcpFrCqYlmX1E9bM"

REMOTE = r'''set -u
export LC_ALL=C
echo DIAG_BEGIN
awk '{printf "uptime_seconds=%d\n",$1}' /proc/uptime
awk '/^MemTotal:/{printf "ram_total_mib=%d\n",$2/1024} /^MemAvailable:/{printf "ram_available_mib=%d\n",$2/1024} /^SwapTotal:/{printf "swap_mib=%d\n",$2/1024} /^SwapFree:/{printf "swap_free_mib=%d\n",$2/1024}' /proc/meminfo
if pgrep -x dnf >/dev/null || pgrep -x rpm >/dev/null || pgrep -f 'dnf-automatic|packagekitd' >/dev/null; then echo package_process_active=1; else echo package_process_active=0; fi
# Processos com mais memória residente (somente nome do executável e MiB).
ps -eo rss=,comm= --sort=-rss | head -10 | awk '{gsub(/[^A-Za-z0-9_.-]/,"_",$2); printf "top_rss_%s=%d\n",$2,$1/1024}'
for f in /var/lib/rpm/*; do n=$(basename "$f" | tr -c 'A-Za-z0-9_.-\n' '_'); printf 'rpmdb_file_%s=%d\n' "$n" "$(stat -c %s "$f")"; done
start=$(date +%s)
count=$(timeout 240 nice -n 10 rpm -qa 2>/dev/null | wc -l); rc=${PIPESTATUS[0]}
printf 'rpm_qa_rc=%s\nrpm_qa_seconds=%s\nrpm_qa_count=%s\n' "$rc" "$(( $(date +%s) - start ))" "$count"
start=$(date +%s)
timeout 240 nice -n 10 rpmdb --verifydb >/dev/null 2>&1; rc=$?
printf 'rpmdb_verifydb_rc=%s\nrpmdb_verifydb_seconds=%s\n' "$rc" "$(( $(date +%s) - start ))"
for p in postgresql17-libs postgresql17 postgresql17-server postgresql17-contrib pgdg-redhat-repo; do
  k=$(echo "$p" | tr '-' '_')
  v=$(timeout 60 rpm -q --qf '%{VERSION}-%{RELEASE}.%{ARCH}' "$p" 2>/dev/null) && printf 'pkg_%s=%s\n' "$k" "$v" || printf 'pkg_%s=ausente\n' "$k"
  if rpm -q "$p" >/dev/null 2>&1; then
    n=$(timeout 120 rpm -V "$p" 2>/dev/null | grep -vc '^\S\{9\}  c ' ); printf 'verify_%s_divergencias=%s\n' "$k" "$n"
    m=$(timeout 120 rpm -V "$p" 2>/dev/null | grep -c 'missing' ); printf 'verify_%s_ausentes=%s\n' "$k" "$m"
  fi
done
# Pacotes instalados nas últimas 48 h (nomes apenas).
now=$(date +%s)
timeout 120 rpm -qa --qf '%{INSTALLTIME} %{NAME}\n' 2>/dev/null | awk -v n="$now" '$1>n-172800{print $2}' | sort | while read -r name; do printf 'recent_pkg=%s\n' "$name"; done
python3 - <<'PYDB'
import sqlite3
try:
    db = sqlite3.connect("file:/var/lib/dnf/history.sqlite?mode=ro", uri=True, timeout=5)
    rows = db.execute("select id, state, dt_begin, dt_end from trans order by id desc limit 4").fetchall()
    for tid, state, b, e in rows:
        print("dnf_trans_%d_state=%s" % (tid, state))
        print("dnf_trans_%d_finished=%d" % (tid, int(bool(e))))
        for st, cnt in db.execute("select state, count(*) from trans_item where trans_id=? group by state", (tid,)):
            print("dnf_trans_%d_items_state_%s=%d" % (tid, st, cnt))
except Exception as exc:
    print("dnf_history_read=" + type(exc).__name__)
PYDB
if test -x /usr/pgsql-17/bin/postgres; then v=$(timeout 30 /usr/pgsql-17/bin/postgres --version 2>/dev/null | awk '{print $NF}'); echo "pg_binary_version=${v:-erro}"; else echo pg_binary_version=ausente; fi
if test -x /usr/pgsql-17/bin/postgresql-17-setup; then echo pg_setup_present=1; else echo pg_setup_present=0; fi
if systemctl cat postgresql-17.service >/dev/null 2>&1; then echo pg_unit_present=1; else echo pg_unit_present=0; fi
if test -f /usr/pgsql-17/share/extension/pg_trgm.control; then echo pg_trgm_control=1; else echo pg_trgm_control=0; fi
if test -f /var/lib/pgsql/17/data/PG_VERSION; then echo cluster_exists=1; else echo cluster_exists=0; fi
if id postgres >/dev/null 2>&1; then echo postgres_user=1; else echo postgres_user=0; fi
echo "selinux=$(getenforce 2>/dev/null || echo desconhecido)"
journalctl --list-boots --no-pager 2>/dev/null | awk 'END{print "boots_registrados=" NR}'
journalctl -k -b -1 --no-pager -q 2>/dev/null | awk 'tolower($0) ~ /out of memory|oom-kill|killed process/{n++} END{print "kernel_oom_boot_anterior=" n+0}'
journalctl -k -b -1 --no-pager -q 2>/dev/null | awk 'tolower($0) ~ /killed process/{for(i=1;i<=NF;i++) if($i ~ /^\(.*\)$/){g=$i; gsub(/[^A-Za-z0-9_.-]/,"",g); print "oom_killed_boot_anterior=" g}}' | sort | uniq -c | awk '{print $2"_x"$1}'
if test -f /var/lib/diztudo-pg17-install-v3/result.log; then grep -oE '^PHASE=[a-z_]+$' /var/lib/diztudo-pg17-install-v3/result.log | tr '=' ' ' | awk '{print "v3_fase=" $2}'; grep -oE 'INSTALL_ERROR phase=[a-z_]+ line=[0-9]+ code=[0-9]+' /var/lib/diztudo-pg17-install-v3/result.log | awk '{gsub(/ /,"_"); print "v3_erro=" $0}'; fi
df -BM --output=avail / | awk 'NR==2{gsub(/M/,"");print "root_free_mib="$1}'
echo DIAG_END
'''

SAFE = re.compile(r"DIAG_(BEGIN|END)|[a-z0-9_]+=[A-Za-z0-9_.:+~=-]{0,80}")

def executar(remote, safe, timeout=1500, depois=None):
    """Conecta na micro-2 com a chave de host fixada e executa um script fixo, imprimindo só linhas seguras."""
    cfg = oci.config.from_file()
    require(cfg["region"] == "sa-saopaulo-1", "Regiao inesperada.")
    compartment = os.environ["TENANCY"]
    opts = dict(timeout=(10, 35), retry_strategy=oci.retry.NoneRetryStrategy())
    compute = oci.core.ComputeClient(cfg, **opts)
    network = oci.core.VirtualNetworkClient(cfg, **opts)
    vms = [i for i in all_rows(compute.list_instances, compartment)
           if i.display_name == NAME and i.lifecycle_state != "TERMINATED"]
    require(len(vms) == 1, "Identidade da micro-2 nao confirmada.")
    vm = vms[0]
    require(vm.shape == "VM.Standard.E2.1.Micro" and vm.lifecycle_state == "RUNNING",
            "Shape ou estado da micro-2 inesperado.")
    vnics = [network.get_vnic(a.vnic_id).data
             for a in all_rows(compute.list_vnic_attachments, compartment, instance_id=vm.id)
             if a.lifecycle_state == "ATTACHED" and a.vnic_id]
    primary = [v for v in vnics if v.is_primary]
    require(len(primary) == 1 and primary[0].public_ip, "VNIC primaria sem IP publico confirmado.")
    ip = ipaddress.IPv4Address(primary[0].public_ip)
    require(ip.is_global, "Endereco publico inesperado.")
    key = os.environ["ORACLE_SSH_KEY_FILE"]
    derived = subprocess.run(["ssh-keygen", "-y", "-P", "", "-f", key], capture_output=True, text=True, timeout=10)
    expected = (ROOT / "diztudo-bd.pub").read_text().split()
    require(derived.returncode == 0 and derived.stdout.split()[:2] == expected[:2], "Chave SSH divergente.")
    with tempfile.TemporaryDirectory() as tmp:
        known = Path(tmp) / "known_hosts"
        scan = subprocess.run(["ssh-keyscan", "-T", "15", "-t", "ed25519,ecdsa,rsa", str(ip)],
                              capture_output=True, text=True, timeout=60)
        match = None
        for line in scan.stdout.splitlines():
            parts = line.split()
            if len(parts) != 3 or parts[0] != str(ip):
                continue
            known.write_text(line + "\n")
            fp = subprocess.run(["ssh-keygen", "-lf", str(known)], capture_output=True, text=True, timeout=10)
            if EXPECTED_FP in fp.stdout:
                match = line
        require(match is not None, "Chave de host esperada ausente; nenhum comando enviado.")
        known.write_text(match + "\n")
        print("ssh_host_key_pinned=1", flush=True)
        cmd = ["ssh", "-F", "/dev/null", "-i", key, "-o", "IdentitiesOnly=yes", "-o", "BatchMode=yes",
               "-o", "StrictHostKeyChecking=yes", "-o", "UserKnownHostsFile=" + str(known),
               "-o", "GlobalKnownHostsFile=/dev/null", "-o", "ConnectTimeout=15", "-o", "ConnectionAttempts=1",
               "-o", "ForwardAgent=no", "-o", "ClearAllForwardings=yes", "-o", "ServerAliveInterval=15",
               "-o", "ServerAliveCountMax=8", "-o", "LogLevel=ERROR", "-T", "opc@" + str(ip), "sudo -n bash -s"]
        r = subprocess.run(cmd, input=remote, capture_output=True, text=True, timeout=timeout)
        lines = r.stdout.splitlines()
        for line in lines:
            if safe.fullmatch(line):
                print(line, flush=True)
        require(r.returncode == 0 and "DIAG_END" in lines, "Diagnostico incompleto; codigo SSH=" + str(r.returncode))
        extra = depois(cmd) if depois else None
        return lines, extra

def main():
    executar(REMOTE, SAFE)

if __name__ == "__main__":
    try:
        main()
    except RuntimeError as exc:
        print("::error::" + str(exc)); sys.exit(1)
    except Exception as exc:
        print("::error::Diagnostico interrompido: " + type(exc).__name__); sys.exit(1)
