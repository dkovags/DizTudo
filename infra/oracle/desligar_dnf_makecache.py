"""PD0031: desliga o dnf-makecache.timer nas duas micros. Aprovado pelo Diego no chat em 12/12/2026 ("Desligar").

O dnf automático esgotou a memória de 1 GB e travou a micro-2 por horas (CT0271). Só para e desativa o
timer (e o serviço, se estiver rodando); não remove pacotes, não reinicia e não muda o dnf manual.
"""
import os
import re
import sys

import oci
from diagnostico_recuperacao_pg17 import require
from ssh_vm import executar, vm_e_vnic

VMS = (("diztudo-micro-2", "SHA256:jQJUpNwxCy0HiZ5Robf8u9z1fkZCcpFrCqYlmX1E9bM"),
       ("diztudo-micro-1", "SHA256:Zs/wcM5Ce/KlG4VR7IO/4MkWcqpYB5t+L5azlka5rk4"))
SAFE = re.compile(r"DIAG_(BEGIN|END)|[A-Za-z0-9_]+=[A-Za-z0-9_.:+~,-]{0,80}")
REMOTO = r'''set -uo pipefail
echo DIAG_BEGIN
echo antes_timer=$(systemctl is-enabled dnf-makecache.timer 2>/dev/null || echo ausente)
systemctl disable --now dnf-makecache.timer >/dev/null 2>&1 || true
systemctl stop dnf-makecache.service >/dev/null 2>&1 || true
echo depois_timer_habilitado=$(systemctl is-enabled dnf-makecache.timer 2>/dev/null || echo ausente)
echo depois_timer_ativo=$(systemctl is-active dnf-makecache.timer 2>/dev/null || true)
echo dnf_rodando=$(pgrep -xc dnf || true)
echo pg_ativo=$(systemctl is-active postgresql-17 2>/dev/null || echo ausente)
echo mem_disp_mib=$(awk '/MemAvailable/{print int($2/1024)}' /proc/meminfo)
echo DIAG_END
'''


def main():
    cfg = oci.config.from_file()
    comp = os.environ["TENANCY"]
    falhas = []
    for nome, fp in VMS:
        print("FASE=" + nome.replace("diztudo-", "").replace("-", ""), flush=True)
        _, vnic = vm_e_vnic(cfg, comp, nome)
        lines = executar(vnic.public_ip, fp, REMOTO, SAFE, timeout=180)
        v = dict(l.split("=", 1) for l in lines if "=" in l and SAFE.fullmatch(l))
        if v.get("depois_timer_habilitado") not in ("disabled", "ausente") or v.get("depois_timer_ativo") == "active":
            falhas.append(nome)
    require(not falhas, "Timer ainda ativo em: " + ",".join(falhas))
    print("DNF_MAKECACHE_DESLIGADO=1", flush=True)


if __name__ == "__main__":
    try:
        main()
    except RuntimeError as exc:
        print("::error::" + str(exc)); sys.exit(1)
    except Exception as exc:
        print("::error::Execucao interrompida: " + type(exc).__name__); sys.exit(1)
