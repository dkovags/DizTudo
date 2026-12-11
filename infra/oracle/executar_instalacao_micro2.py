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
        script = (ROOT / "instalar_postgres.sh").read_text()
        process = subprocess.Popen(cmd, stdin=subprocess.PIPE, stdout=subprocess.PIPE,
                                   stderr=subprocess.DEVNULL, text=True, bufsize=1)
        process.stdin.write(script)
        process.stdin.close()
        confirmed = False
        pattern = re.compile(r"(?:PHASE=[a-z_]+|INSTALL_ERROR phase=[a-z_]+ line=[0-9]+ code=[0-9]+|(?:swap_mib|service_active|service_enabled|pg_trgm_available|hba_errors|loopback_only|max_connections)=[0-9]+|(?:postgresql17-server|postgresql17-contrib|server_version)=[0-9.]+|(?:shared_buffers|work_mem|maintenance_work_mem)=[0-9]+(?:8kB|kB|MB)?|ssl=on|password_encryption=scram-sha-256|listen_addresses=localhost|selinux=(?:Enforcing|Permissive|Disabled)|INSTALL_CONFIRMED)")
        for line in process.stdout:
            line = line.strip()
            if pattern.fullmatch(line):
                print(line, flush=True)
                confirmed |= line == "INSTALL_CONFIRMED"
        code = process.wait()
        require(code == 0 and confirmed, "Instalacao nao confirmada; codigo SSH=" + str(code))

if __name__ == "__main__":
    try:
        main()
    except RuntimeError as exc:
        print("::error::" + str(exc))
        sys.exit(1)
    except Exception as exc:
        print("::error::Execucao interrompida: " + type(exc).__name__)
        sys.exit(1)
