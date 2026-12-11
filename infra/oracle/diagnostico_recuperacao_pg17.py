"""PD0031: executar somente o instalador versionado na micro-2, com chave do host fixada."""
import ipaddress
import os
from pathlib import Path
import re
import subprocess
import sys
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
        scan = subprocess.run(["ssh-keyscan", "-T", "10", "-t", "ed25519,ecdsa,rsa", str(ip)],
                              capture_output=True, text=True, timeout=45)
        matches = []
        for line in scan.stdout.splitlines():
            if len(line.split()) != 3 or line.split()[0] != str(ip):
                continue
            known.write_text(line + "\n")
            fp = subprocess.run(["ssh-keygen", "-lf", str(known)], capture_output=True,
                                text=True, timeout=10)
            if expected_fp in fp.stdout.split():
                matches.append(line)
        require(len(matches) == 1, "Chave do servidor nao corresponde ao diagnostico aprovado.")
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
echo RECOVERY_END
'''
        result = subprocess.run(cmd, input=script, capture_output=True, text=True, timeout=90)
        for line in result.stdout.splitlines():
            if re.fullmatch(r"RECOVERY_(BEGIN|END)|[a-z0-9_-]+=[0-9]+", line):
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
