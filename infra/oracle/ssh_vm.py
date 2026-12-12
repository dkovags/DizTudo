"""PD0031: SSH com a chave versionada e a chave de host fixada, para qualquer uma das VMs do DizTudo.

Mesma lógica do executar() da micro-2 (diagnostico_pacotes_pg17.py), com o nome da VM e a impressão
digital esperada como parâmetros. Imprime só as linhas que passam no filtro dado.
"""
import ipaddress
import os
import socket
import subprocess
import time
import tempfile
from pathlib import Path

import oci
from diagnostico_recuperacao_pg17 import require, all_rows, ROOT

OPTS = dict(timeout=(10, 35), retry_strategy=oci.retry.NoneRetryStrategy())


def vm_e_vnic(cfg, compartment, nome):
    """Instância RUNNING (única com o nome) e sua VNIC primária."""
    compute = oci.core.ComputeClient(cfg, **OPTS)
    network = oci.core.VirtualNetworkClient(cfg, **OPTS)
    vms = [i for i in all_rows(compute.list_instances, compartment)
           if i.display_name == nome and i.lifecycle_state != "TERMINATED"]
    require(len(vms) == 1, "Identidade de " + nome + " nao confirmada.")
    vm = vms[0]
    require(vm.shape == "VM.Standard.E2.1.Micro" and vm.lifecycle_state == "RUNNING",
            "Shape ou estado de " + nome + " inesperado.")
    vnics = [network.get_vnic(a.vnic_id).data
             for a in all_rows(compute.list_vnic_attachments, compartment, instance_id=vm.id)
             if a.lifecycle_state == "ATTACHED" and a.vnic_id]
    primary = [v for v in vnics if v.is_primary]
    require(len(primary) == 1 and primary[0].public_ip, "VNIC primaria de " + nome + " sem IP publico.")
    require(ipaddress.IPv4Address(primary[0].public_ip).is_global, "Endereco publico inesperado.")
    require(ipaddress.IPv4Address(primary[0].private_ip).is_private, "Endereco privado inesperado.")
    return vm, primary[0]


def diagnostico_22(ip):
    """Só para o log: a porta 22 aceita conexão e manda o banner do SSH?"""
    try:
        with socket.create_connection((ip, 22), timeout=10) as c:
            c.settimeout(25)
            try:
                banner = c.recv(64)
            except OSError:
                return "tcp_ok_sem_banner"
            return "banner_ok" if banner.startswith(b"SSH-") else "tcp_ok_banner_estranho"
    except OSError:
        return "tcp_falhou"


def comando_ssh(ip, fp, known_dir):
    key = os.environ["ORACLE_SSH_KEY_FILE"]
    derived = subprocess.run(["ssh-keygen", "-y", "-P", "", "-f", key], capture_output=True, text=True, timeout=10)
    expected = (ROOT / "diztudo-bd.pub").read_text().split()
    require(derived.returncode == 0 and derived.stdout.split()[:2] == expected[:2], "Chave SSH divergente.")
    known = Path(known_dir) / "known_hosts"
    match = None
    for tentativa in range(6):
        if tentativa:
            time.sleep(20)
        scan = subprocess.run(["ssh-keyscan", "-T", "25", "-t", "ed25519,ecdsa,rsa", ip],
                              capture_output=True, text=True, timeout=90)
        for line in scan.stdout.splitlines():
            parts = line.split()
            if len(parts) != 3 or parts[0] != ip:
                continue
            known.write_text(line + "\n")
            out = subprocess.run(["ssh-keygen", "-lf", str(known)], capture_output=True, text=True, timeout=10)
            if fp in out.stdout:
                match = line
        if match:
            break
        print("ssh_keyscan_tentativa_" + str(tentativa + 1) + "=" + diagnostico_22(ip), flush=True)
    require(match is not None, "Chave de host esperada ausente; nenhum comando enviado.")
    known.write_text(match + "\n")
    return ["ssh", "-F", "/dev/null", "-i", key, "-o", "IdentitiesOnly=yes", "-o", "BatchMode=yes",
            "-o", "StrictHostKeyChecking=yes", "-o", "UserKnownHostsFile=" + str(known),
            "-o", "GlobalKnownHostsFile=/dev/null", "-o", "ConnectTimeout=15", "-o", "ConnectionAttempts=1",
            "-o", "ForwardAgent=no", "-o", "ClearAllForwardings=yes", "-o", "ServerAliveInterval=15",
            "-o", "ServerAliveCountMax=8", "-o", "LogLevel=ERROR", "-T", "opc@" + ip, "sudo -n bash -s"]


def executar(ip, fp, remote, safe, timeout=600, exigir_fim=True):
    """Roda um script fixo como root na VM; devolve as linhas da saída (só as seguras são impressas)."""
    with tempfile.TemporaryDirectory() as tmp:
        cmd = comando_ssh(ip, fp, tmp)
        r = subprocess.run(cmd, input=remote, capture_output=True, text=True, timeout=timeout)
    lines = r.stdout.splitlines()
    for line in lines:
        if safe.fullmatch(line):
            print(line, flush=True)
    if exigir_fim:
        require(r.returncode == 0 and "DIAG_END" in lines, "Execucao remota incompleta; codigo SSH=" + str(r.returncode))
    return lines
