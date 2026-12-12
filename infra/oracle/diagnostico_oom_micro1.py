"""PD0031, etapa 3: somente leitura na micro-1. Quem foi encerrado por falta de memória durante a
instalação e se os pacotes ficaram íntegros (rpm -V). Não altera nada.
"""
import os
import re
import sys

import oci
from diagnostico_recuperacao_pg17 import require
from ssh_vm import executar, vm_e_vnic

FP_M1 = "SHA256:Zs/wcM5Ce/KlG4VR7IO/4MkWcqpYB5t+L5azlka5rk4"
SAFE = re.compile(r"DIAG_(BEGIN|END)|[A-Za-z0-9_]+=[A-Za-z0-9_.:+~,'()-]{0,160}")
LEITURA = r'''set -uo pipefail
echo DIAG_BEGIN
K=$(journalctl -k -b --no-pager -o short-unix 2>/dev/null || true)
echo oom_eventos=$(printf '%s\n' "$K" | grep -c 'Out of memory: Killed process' || true)
printf '%s\n' "$K" | grep 'Out of memory: Killed process' | while read -r t r; do
  nome=$(printf '%s' "$r" | sed -n 's/.*Killed process [0-9]* (\([A-Za-z0-9_.-]*\)).*/\1/p')
  echo "oom_morto=$(date -u -d @${t%%.*} +%H%M)_${nome}"
done
printf '%s\n' "$K" | grep 'invoked oom-killer' | while read -r t r; do
  nome=$(printf '%s' "$r" | sed -n 's/.* \([A-Za-z0-9_.-]*\) invoked oom-killer.*/\1/p')
  echo "oom_pedido=$(date -u -d @${t%%.*} +%H%M)_${nome}"
done
echo dnf_makecache_timer=$(systemctl is-enabled dnf-makecache.timer 2>/dev/null || echo ausente)
echo dnf_makecache_inicios=$(journalctl -b -u dnf-makecache --no-pager -o cat 2>/dev/null | grep -c 'Starting dnf makecache' || true)
echo dnf_historico_ultimas=$(dnf history list 2>/dev/null | awk -F'|' 'NR>2 && NR<=8 {gsub(/ /,"",$4); gsub(/ /,"",$5); printf "%s:%s,", $4, $5}' | tr -cd 'A-Za-z0-9_:,-' | sed 's/,$//')
falhas=0
for p in php-cli php-common php-mbstring php-pgsql php-pdo php-xml php-process php-intl php-pecl-zip poppler-utils git-core postgresql17 postgresql17-libs; do
  rpm -q "$p" >/dev/null 2>&1 || { falhas=$((falhas+1)); echo "pacote_ausente=$p"; continue; }
  rpm -V "$p" 2>/dev/null | grep -v ' c ' | grep -q . && { falhas=$((falhas+1)); echo "pacote_alterado=$p"; }
done
echo pacotes_com_problema=$falhas
echo rpmdb_ok=$(rpm -qa >/dev/null 2>&1 && echo 1 || echo 0)
echo DIAG_END
'''


def main():
    cfg = oci.config.from_file()
    _, vnic = vm_e_vnic(cfg, os.environ["TENANCY"], "diztudo-micro-1")
    executar(vnic.public_ip, FP_M1, LEITURA, SAFE, timeout=180)
    print("DIAG_SOMENTE_LEITURA=1", flush=True)


if __name__ == "__main__":
    try:
        main()
    except RuntimeError as exc:
        print("::error::" + str(exc)); sys.exit(1)
    except Exception as exc:
        print("::error::Diagnostico interrompido: " + type(exc).__name__); sys.exit(1)
