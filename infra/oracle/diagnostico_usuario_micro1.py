"""PD0031, etapa 3: somente leitura na micro-1, para ver por que a criação do usuário de serviço falhou.

Lê o fim do registro da etapa 3 (só as linhas do useradd, com espaços e barras trocados) e o estado
de usuário, grupo e diretório. Não altera nada.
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
L=/var/log/diztudo-etapa3.log
echo log_existe=$([ -f $L ] && echo 1 || echo 0)
grep -n 'useradd\|usuario\|passwd\|group' $L 2>/dev/null | tail -8 | while IFS= read -r l; do echo "log_linha=$(printf '%s' "$l" | tr ' /' '_~' | tr -cd "A-Za-z0-9_.:+~,'()-" | cut -c1-160)"; done
echo id_diztudo=$(id diztudo >/dev/null 2>&1 && echo 1 || echo 0)
echo grupo_diztudo=$(getent group diztudo >/dev/null && echo 1 || echo 0)
echo srv_existe=$([ -d /srv ] && echo 1 || echo 0)
echo srv_diztudo_existe=$([ -e /srv/diztudo ] && echo 1 || echo 0)
echo srv_contexto=$(stat -c %C /srv 2>/dev/null | tr -cd 'A-Za-z0-9_:')
echo nologin_existe=$([ -x /sbin/nologin ] && echo 1 || echo 0)
echo useradd_existe=$(command -v useradd >/dev/null && echo 1 || echo 0)
echo selinux_negacoes=$(ausearch -m avc -ts today 2>/dev/null | grep -c 'useradd' || true)
echo status_arquivo=$(tail -3 /var/lib/diztudo-etapa3/status 2>/dev/null | tr '\n ' ',_' | tr -cd 'A-Za-z0-9_=,.-')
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
