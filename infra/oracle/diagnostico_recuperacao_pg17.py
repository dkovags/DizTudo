"""PD0031: diagnostico de recuperacao somente leitura, com chave SSH fixada."""
import ipaddress
import os
from pathlib import Path
import re
import subprocess
import sys
import socket
import time
import tempfile

import oci

NAME = "diztudo-micro-2"
ROOT = Path(__file__).resolve().parent
def require(ok, message):
    if not ok:
        raise RuntimeError(message)

def all_rows(method, *args, **kwargs):
    return oci.pagination.list_call_get_all_results(method, *args, **kwargs).data

def allows_ssh(rule):
    if rule.source_type != "CIDR_BLOCK" or rule.protocol not in ("6", "all"):
        return False
    if rule.protocol == "all" or not rule.tcp_options or not rule.tcp_options.destination_port_range:
        return True
    p = rule.tcp_options.destination_port_range
    return p.min <= 22 <= p.max

def main():
    cfg = oci.config.from_file()
    require(cfg["region"] == "sa-saopaulo-1", "Regiao inesperada.")
    compartment = os.environ["TENANCY"]
    opts = dict(timeout=(10, 35), retry_strategy=oci.retry.NoneRetryStrategy())
    compute = oci.core.ComputeClient(cfg, **opts)
    network = oci.core.VirtualNetworkClient(cfg, **opts)
    instances = [i for i in all_rows(compute.list_instances, compartment)
                 if i.display_name == NAME and i.lifecycle_state != "TERMINATED"]
    require(len(instances) == 1, "Identidade da micro-2 nao confirmada.")
    vm = instances[0]
    require(vm.shape == "VM.Standard.E2.1.Micro" and vm.lifecycle_state == "RUNNING",
            "Shape ou estado da micro-2 inesperado.")
    print("micro-2: RUNNING; AMD confirmada.", flush=True)
    attachments = all_rows(compute.list_vnic_attachments, compartment, instance_id=vm.id)
    vnics = [network.get_vnic(a.vnic_id).data for a in attachments
             if a.lifecycle_state == "ATTACHED" and a.vnic_id]
    primary = [v for v in vnics if v.is_primary]
    require(len(primary) == 1 and primary[0].public_ip, "VNIC primaria sem IP publico confirmado.")
    vnic = primary[0]
    ip = ipaddress.IPv4Address(vnic.public_ip)
    require(ip.is_global, "Endereco publico inesperado.")
    subnet = network.get_subnet(vnic.subnet_id).data
    rules = [r for sid in subnet.security_list_ids
             for r in (network.get_security_list(sid).data.ingress_security_rules or [])
             if allows_ssh(r)]
    print("security_list_tcp22_regras=" + str(len(rules)))
    print("security_list_tcp22_publica=" + str(int(any(r.source == "0.0.0.0/0" for r in rules))))
    require(bool(rules), "Nenhuma regra TCP 22 na security list; nenhuma alteracao realizada.")
    key = os.environ["ORACLE_SSH_KEY_FILE"]
    derived = subprocess.run(["ssh-keygen", "-y", "-P", "", "-f", key],
                             capture_output=True, text=True, timeout=10)
    expected = (ROOT / "diztudo-bd.pub").read_text().split()
    require(derived.returncode == 0 and len(expected) >= 2 and
            derived.stdout.split()[:2] == expected[:2],
            "Chave SSH ausente, protegida por senha ou divergente da publica versionada.")
    print("ssh_key_match=1", flush=True)
    # Fixar a chave observada no diagnóstico aprovado, antes de enviar comandos.
    expected_fp = "SHA256:jQJUpNwxCy0HiZ5Robf8u9z1fkZCcpFrCqYlmX1E9bM"
    with tempfile.TemporaryDirectory() as tmp:
        known = Path(tmp) / "known_hosts"
        matches = []
        for attempt in range(1, 4):
            print("probe_attempt=" + str(attempt), flush=True)
            try:
                with socket.create_connection((str(ip), 22), timeout=8) as conn:
                    print("tcp22_connected=1", flush=True)
                    conn.settimeout(8)
                    try:
                        banner = conn.recv(256)
                        print("ssh_banner=" + str(int(banner.startswith(b"SSH-"))), flush=True)
                    except socket.timeout:
                        print("ssh_banner_timeout=1", flush=True)
            except OSError as exc:
                print("tcp22_connected=0; reason=" + type(exc).__name__, flush=True)
            scan = subprocess.run(["ssh-keyscan", "-T", "12", "-t", "ed25519,ecdsa,rsa", str(ip)],
                                  capture_output=True, text=True, timeout=45)
            seen = set()
            for line in scan.stdout.splitlines():
                parts = line.split()
                if len(parts) != 3 or parts[0] != str(ip):
                    continue
                known.write_text(line + "\n")
                fp = subprocess.run(["ssh-keygen", "-lf", str(known)], capture_output=True,
                                    text=True, timeout=10)
                if fp.returncode != 0:
                    continue
                digest = re.search(r"SHA256:[A-Za-z0-9+/=]+", fp.stdout)
                if not digest:
                    continue
                seen.add(digest.group())
                if digest.group() == expected_fp and line not in matches:
                    matches.append(line)
            print("host_keys_received=" + str(len(seen)), flush=True)
            print("host_key_expected_seen=" + str(int(bool(matches))), flush=True)
            if seen:
                break
            if attempt < 3:
                time.sleep(5)
        require(len(matches) == 1, "Chave esperada ausente: sem resposta SSH ou identidade divergente.")
        known.write_text(matches[0] + "\n")
        print("ssh_host_key_pinned=1", flush=True)
        cmd = ["ssh", "-F", "/dev/null", "-i", key, "-o", "IdentitiesOnly=yes",
               "-o", "BatchMode=yes", "-o", "StrictHostKeyChecking=yes",
               "-o", "UserKnownHostsFile=" + str(known), "-o", "GlobalKnownHostsFile=/dev/null",
               "-o", "ConnectTimeout=15", "-o", "ConnectionAttempts=1",
               "-o", "ForwardAgent=no", "-o", "ClearAllForwardings=yes",
               "-o", "ServerAliveInterval=15", "-o", "ServerAliveCountMax=3",
               "-o", "LogLevel=ERROR", "-T", "opc@" + str(ip), "sudo -n bash -s"]
        script = r'''set -u
export LC_ALL=C
echo RECOVERY_BEGIN
awk '/^MemAvailable:/{printf "ram_available_mib=%d\n",$2/1024} /^SwapTotal:/{printf "swap_mib=%d\n",$2/1024}' /proc/meminfo
awk '{printf "uptime_seconds=%d\n",$1}' /proc/uptime
df -BM --output=avail / | awk 'NR==2{gsub(/M/,"");print "root_free_mib="$1}'
for p in pgdg-redhat-repo postgresql17-server postgresql17-contrib; do
  if rpm -q "$p" >/dev/null 2>&1; then printf '%s=1\n' "$p"; else printf '%s=0\n' "$p"; fi
done
if pgrep -x dnf >/dev/null || pgrep -x rpm >/dev/null; then echo package_process_active=1; else echo package_process_active=0; fi
if test -f /var/lib/pgsql/17/data/PG_VERSION; then echo cluster_exists=1; else echo cluster_exists=0; fi
if systemctl is-active --quiet postgresql-17; then echo service_active=1; else echo service_active=0; fi
log=/var/log/diztudo-postgres17-install.log
if test -f "$log"; then
  echo install_log_exists=1
  for term in "out of memory" "killed" "error" "failed" "timeout" "no match" "gpg" "curl" "nothing to do" "complete" "transaction" "mirror"; do
    count=$(grep -icF "$term" "$log" || true)
    printf 'log_%s=%s\n' "$(echo "$term" | tr ' ' '_')" "$count"
  done
else echo install_log_exists=0; fi
journalctl -k -b --no-pager -q 2>/dev/null | awk 'tolower($0) ~ /out of memory|oom-kill|killed process/{n++} END{print "kernel_oom_events=" n+0}'

# Diagnóstico da segunda tentativa: somente leitura; nunca imprimir URLs ou logs brutos.
unit=diztudo-pg17-install-v2.service
systemctl show "$unit" -p ActiveState -p SubState -p Result -p ExecMainStatus
for repo in ol9_baseos_latest ol9_appstream ol9_codeready_builder pgdg-common pgdg17; do
  if grep -qFx "[$repo]" /etc/yum.repos.d/*.repo 2>/dev/null; then
    printf 'repo_%s=1\n' "$repo"
  else printf 'repo_%s=0\n' "$repo"; fi
done
if test -f "$log"; then
  python3 - "$log" <<'PYLOG'
import sys,re
from pathlib import Path
s=Path(sys.argv[1]).read_text(errors="replace")
patterns={
 "metadata":r"failed to download metadata|cannot download repomd|cannot prepare internal mirrorlist",
 "unknown_repo":r"unknown repo|no matching repo",
 "http_404":r"\b404\b",
 "http_403":r"\b403\b",
 "dns":r"could not resolve|curl error \(6\)",
 "timeout":r"timed out|timeout|curl error \(28\)",
 "dependency":r"nothing provides|conflicting requests|cannot install the best candidate",
 "filtered":r"modular filtering|exclude filtering",
 "gpg":r"gpg check failed|public key.*not installed|gpg signature",
 "no_match":r"no match for argument|unable to find a match",
 "transaction":r"transaction test error|rpm transaction failed",
 "disk":r"no space left|more space needed",
 "memory":r"out of memory|cannot allocate memory|killed",
 "unsupported_release":r"unsupported|release version",
}
for k,p in patterns.items():
 print("cause_"+k+"="+str(len(re.findall(p,s,re.I))))
# Somente nomes de pacotes e repos conhecidos, sem conteúdo livre.
for line in s.splitlines():
 if re.search(r"nothing provides|conflicting requests|cannot install|failed to download metadata|unknown repo|no matching repo",line,re.I):
  for token in re.findall(r"\b(?:pgdg17|pgdg-common|ol9_[a-z_]+|postgresql17(?:-[a-z0-9]+)?|libicu(?:[a-z0-9-]+)?|libzstd(?:[a-z0-9-]+)?|libxml2|libxslt|llvm-libs|libpq|openssl-libs|libicu[.]so[.][0-9]+|libldap[.]so[.][0-9]+)\b",line):
   print("error_token="+token)
PYLOG
fi
journalctl -k -b --no-pager -q 2>/dev/null | awk 'tolower($0) ~ /memory cgroup out of memory|oom-kill|killed process/{n++} END{print "kernel_oom_current_boot=" n+0}'

# Reconciliar tarefa v3 sem relançar nem interromper processos.
unit=diztudo-pg17-install-v3.service
for prop in LoadState ActiveState SubState Result ExecMainStatus; do
    value=$(systemctl show "$unit" -p "$prop" --value 2>/dev/null || true)
    printf 'v3_%s=%s\n' "$prop" "$value"
done
awk '/^SwapFree:/{printf "swap_free_mib=%d\n",$2/1024}' /proc/meminfo
if test -r /proc/pressure/memory; then
    awk '/^full /{for(i=2;i<=NF;i++)if($i~/^avg10=/){sub(/^avg10=/,"",$i);print "memory_full_avg10=" $i}}' /proc/pressure/memory
fi
if test -f /var/lib/diztudo-pg17-install-v3/result.log; then
    awk '/^PHASE=[a-z_]+$/{phase=$0} END{if(phase!="")print "v3_last_" phase}' /var/lib/diztudo-pg17-install-v3/result.log
    if grep -Fxq INSTALL_CONFIRMED /var/lib/diztudo-pg17-install-v3/result.log; then echo v3_install_confirmed=1; else echo v3_install_confirmed=0; fi
else echo v3_result_log_absent=1; fi
if timeout 10 rpm -qa >/dev/null 2>&1; then echo rpm_read_ok=1; else echo rpm_read_ok=0; fi
if systemctl is-active --quiet postgresql-17 && test -x /usr/pgsql-17/bin/psql; then
    timeout 10 runuser -u postgres -- /usr/pgsql-17/bin/psql -X -w -At -d postgres -c "select 'server_version='||current_setting('server_version');" 2>/dev/null || true
fi
echo RECOVERY_END
'''
        result = subprocess.run(cmd, input=script, capture_output=True, text=True, timeout=90)
        for line in result.stdout.splitlines():
            if re.fullmatch(r"RECOVERY_(BEGIN|END)|[a-z0-9_-]+=[0-9]+|(?:ActiveState|SubState|Result)=[a-z-]+|ExecMainStatus=[0-9]+|error_token=[a-zA-Z0-9_.-]+|v3_(?:LoadState|ActiveState|SubState|Result)=[a-z-]+|v3_ExecMainStatus=[0-9]+|v3_last_PHASE=[a-z_]+|(?:memory_full_avg10|server_version)=[0-9.]+", line):
                print(line, flush=True)
        require(result.returncode == 0 and "RECOVERY_END" in result.stdout.splitlines(),
                "Diagnostico de recuperacao nao confirmado; codigo SSH=" + str(result.returncode))

if __name__ == "__main__":
    try:
        main()
    except RuntimeError as exc:
        print("::error::" + str(exc))
        sys.exit(1)
    except Exception as exc:
        print("::error::Diagnostico interrompido: " + type(exc).__name__)
        sys.exit(1)
