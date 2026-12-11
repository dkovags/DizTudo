"""PD0031: SSH somente leitura na micro-2, com descoberta OCI somente leitura."""
import ipaddress
import os
from pathlib import Path
import re
import subprocess
import sys
import tempfile

import oci
from diagnostico_f1 import PROBE, sanitized

NAME = "diztudo-micro-2"
ROOT = Path(__file__).resolve().parent
# Acrescenta apenas consultas; nenhum pacote, serviço ou configuração é alterado.
REMOTE = PROBE.replace('echo DIAG_END', r'''
case "$(uname -m)" in x86_64) echo arch=x86_64;; aarch64) echo arch=aarch64;; *) echo arch=other;; esac
if command -v rpm >/dev/null 2>&1 && rpm -q postgresql17-server >/dev/null 2>&1; then echo pg17_server=1; else echo pg17_server=0; fi
if command -v curl >/dev/null 2>&1; then
    code=$(curl --head --silent --output /dev/null --write-out '%{http_code}' --connect-timeout 5 --max-time 12 https://download.postgresql.org/ || true)
    case "$code" in [0-9][0-9][0-9]) echo "pgdg_http=$code";; *) echo pgdg_http=000;; esac
fi
echo DIAG_END''')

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
    with tempfile.TemporaryDirectory() as tmp:
        known = str(Path(tmp) / "known_hosts")
        cmd = ["ssh", "-F", "/dev/null", "-i", key, "-o", "IdentitiesOnly=yes",
               "-o", "BatchMode=yes", "-o", "StrictHostKeyChecking=accept-new",
               "-o", "UserKnownHostsFile=" + known, "-o", "GlobalKnownHostsFile=/dev/null",
               "-o", "ConnectTimeout=15", "-o", "ConnectionAttempts=1",
               "-o", "ForwardAgent=no", "-o", "ClearAllForwardings=yes",
               "-o", "LogLevel=ERROR", "-T", "opc@" + str(ip), "bash -s"]
        result = subprocess.run(cmd, input=REMOTE, capture_output=True, text=True, timeout=90)
        if Path(known).is_file():
            fp = subprocess.run(["ssh-keygen", "-lf", known], capture_output=True,
                                text=True, timeout=10)
            for fingerprint in re.findall(r"SHA256:[A-Za-z0-9+/=]+", fp.stdout):
                print("ssh_host_fingerprint=" + fingerprint)
        if result.returncode:
            err = result.stderr.lower()
            reason = next((s for s in ("permission denied", "connection timed out",
                                      "connection refused", "host key verification failed",
                                      "no route to host") if s in err), "erro SSH/diagnostico")
            raise RuntimeError("SSH falhou: " + reason + " (codigo " + str(result.returncode) + ").")
        print("ssh_connected=1")
        fields = sanitized(result.stdout)
        lines = result.stdout.splitlines()
        require("DIAG_BEGIN" in lines and "DIAG_END" in lines and
                {"admin", "os", "version", "ram_mib", "ram_available_mib", "swap_mib",
                 "root_mib", "root_free_mib", "disk_mib", "cpu_visible", "postgres_running"} <= fields.keys(),
                "Diagnostico incompleto.")
        for line in lines:
            if re.fullmatch(r"arch=(x86_64|aarch64|other)|pg17_server=[01]|pgdg_http=[0-9]{3}", line):
                k, v = line.split("=", 1)
                fields[k] = v
        for k, v in sorted(fields.items()):
            print(f"{k}={v}")
        print("DIAG_CONFIRMADO: somente leitura; nenhuma instalacao executada.")

if __name__ == "__main__":
    try:
        main()
    except RuntimeError as exc:
        print("::error::" + str(exc))
        sys.exit(1)
    except Exception as exc:
        # Não publicar respostas OCI, comandos com IP ou conteúdo de chaves.
        print("::error::Diagnostico interrompido: " + type(exc).__name__)
        sys.exit(1)
