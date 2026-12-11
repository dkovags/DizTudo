"""PD0031: configuração inicial do PostgreSQL 17 já instalado na micro-2 (sem DNF), com chave do host fixada."""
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
        installer = (ROOT / "configurar_postgres.sh").read_text()
        delimiter = "DIZTUDO_PG17_CONFIG_EOF_20261211"
        require(delimiter not in installer, "Delimitador inesperado.")
        # A tarefa transiente pertence ao systemd, não à sessão SSH.
        launch = r'''set -Eeuo pipefail
export LC_ALL=C
unit=diztudo-pg17-config-v4.service
dir=/var/lib/diztudo-pg17-config-v4
if [[ -e "$dir" ]]; then
    echo EXISTING_ATTEMPT
    exit 0
fi
# Preservar a tentativa anterior e impedir concorrência com ela.
old_state=$(systemctl show diztudo-pg17-install-v3.service -p ActiveState --value 2>/dev/null || true)
case "$old_state" in active|activating|deactivating|reloading) echo PREVIOUS_ATTEMPT_BUSY; exit 22;; esac
available=$(awk '/^MemAvailable:/{print int($2/1024)}' /proc/meminfo)
printf 'ram_available_mib=%s\n' "$available"
if [[ "$available" -lt 100 ]]; then echo RAM_TOO_LOW; exit 20; fi
grep -o 'crashkernel=[^ ]*' /proc/cmdline | head -1 || echo crashkernel=ausente
awk '/^MemTotal:/{printf "mem_total_mib=%d\n",$2/1024}' /proc/meminfo
if test -r /sys/kernel/kexec_crash_size; then awk '{printf "crash_size_mib=%d\n",$1/1048576}' /sys/kernel/kexec_crash_size; fi
if pgrep -x dnf >/dev/null || pgrep -x rpm >/dev/null; then echo PACKAGE_MANAGER_BUSY; exit 21; fi
install -d -m 700 "$dir"
cat > "$dir/install.sh" <<'DIZTUDO_PG17_CONFIG_EOF_20261211'
''' + installer + "\n" + delimiter + r'''
chmod 700 "$dir/install.sh"
systemd-run --unit="$unit" --remain-after-exit \
    --property=Type=exec --property=MemoryAccounting=yes \
    --property=MemoryHigh=320M --property=MemoryMax=512M \
    --property=MemorySwapMax=768M --property=CPUWeight=20 \
    --property=IOWeight=20 --property=Nice=10 \
    --property=RuntimeMaxSec=1500 --property=TimeoutStopSec=30 \
    /bin/bash -c 'umask 077; exec /bin/bash /var/lib/diztudo-pg17-config-v4/install.sh >>/var/lib/diztudo-pg17-config-v4/result.log 2>&1' \
    >/dev/null
echo INSTALL_TASK_STARTED
'''
        result = subprocess.run(cmd, input=launch, capture_output=True, text=True, timeout=90)
        for line in result.stdout.splitlines():
            if re.fullmatch(r"(?:ram_available_mib|mem_total_mib|crash_size_mib)=[0-9]+|crashkernel=[A-Za-z0-9@,:._-]+|INSTALL_TASK_STARTED|EXISTING_ATTEMPT|RAM_TOO_LOW|PACKAGE_MANAGER_BUSY|PREVIOUS_ATTEMPT_BUSY", line):
                print(line, flush=True)
        require(result.returncode == 0, "Lancamento recusado; codigo SSH=" + str(result.returncode))
        status = r'''set -u
export LC_ALL=C
unit=diztudo-pg17-config-v4.service
dir=/var/lib/diztudo-pg17-config-v4
systemctl show "$unit" -p LoadState -p ActiveState -p SubState -p Result -p ExecMainStatus
awk '/^MemAvailable:/{printf "ram_available_mib=%d\n",$2/1024} /^SwapFree:/{printf "swap_free_mib=%d\n",$2/1024}' /proc/meminfo
if [[ -f "$dir/result.log" ]]; then cat "$dir/result.log"; fi
if [[ -f /var/log/diztudo-postgres17-install.log ]]; then
    for term in "error" "failed" "timeout" "killed" "out of memory" "no match" "gpg"; do
        n=$(grep -icF "$term" /var/log/diztudo-postgres17-install.log || true)
        printf 'dnf_%s=%s\n' "$(echo "$term" | tr ' ' '_')" "$n"
    done
fi
'''
        pattern = re.compile(r"(?:PHASE=[a-z_]+|INSTALL_ERROR phase=[a-z_]+ line=[0-9]+ code=[0-9]+|(?:swap_mib|swap_free_mib|ram_available_mib|mem_total_mib|rpm_read_ok|service_active|service_enabled|pg_trgm_available|hba_errors|loopback_only|max_connections|ExecMainStatus|pgdg_metadata_(?:common|17)|dnf_[a-z_]+)=[0-9]+|(?:LoadState|ActiveState|SubState|Result)=[a-z-]+|(?:postgresql17-server|postgresql17-contrib|server_version)=[0-9.]+|(?:shared_buffers|work_mem|maintenance_work_mem)=[0-9]+(?:8kB|kB|MB)?|ssl=on|password_encryption=scram-sha-256|listen_addresses=localhost|selinux=(?:Enforcing|Permissive|Disabled)|INSTALL_CONFIRMED|PACKAGE_MANAGER_BUSY)")
        import time
        deadline = time.monotonic() + 26 * 60
        previous = set()
        misses = 0
        while time.monotonic() < deadline:
            time.sleep(20)
            try:
                result = subprocess.run(cmd, input=status, capture_output=True, text=True, timeout=60)
            except subprocess.TimeoutExpired:
                result = None
            if result is None or result.returncode:
                misses += 1
                print("status_ssh_unavailable=" + str(misses), flush=True)
                if misses >= 3:
                    raise RuntimeError("Conexao de acompanhamento indisponivel; tarefa local pode continuar. Nao relancar.")
                continue
            misses = 0
            lines = {line for line in result.stdout.splitlines() if pattern.fullmatch(line)}
            for line in sorted(lines - previous):
                print(line, flush=True)
            previous = lines
            if {"INSTALL_CONFIRMED", "ActiveState=active", "SubState=exited", "ExecMainStatus=0", "Result=success"} <= lines:
                print("INSTALL_VERIFIED=1", flush=True)
                return
            if "ActiveState=failed" in lines or "LoadState=not-found" in lines or "ActiveState=inactive" in lines:
                raise RuntimeError("Tarefa local nao concluida; nao relancar automaticamente.")
        raise RuntimeError("Prazo de acompanhamento encerrado; consultar estado da tarefa local.")

if __name__ == "__main__":
    try:
        main()
    except RuntimeError as exc:
        print("::error::" + str(exc))
        sys.exit(1)
    except Exception as exc:
        print("::error::Execucao interrompida: " + type(exc).__name__)
        sys.exit(1)
