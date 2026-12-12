"""PD0031, etapa 3: leitura do que travou a micro-2 entre 11/12 e 12/12/2026. Somente leitura.

Origem: recuperar_micro2_etapa3.py (a micro-2 voltou sozinha e não foi reiniciada).

Lê o registro do sistema e do PostgreSQL de 11/12 20h UTC a 12/12 06h UTC e o uso de memória atual.
Imprime só contagens, horários e nomes de processos.
Não muda configuração, pacotes nem dados.
"""
import os
import re
import sys
import time

import oci
from diagnostico_recuperacao_pg17 import require, all_rows
from ssh_vm import OPTS, executar, vm_e_vnic, diagnostico_22

FP_M2 = "SHA256:jQJUpNwxCy0HiZ5Robf8u9z1fkZCcpFrCqYlmX1E9bM"
SAFE = re.compile(r"DIAG_(BEGIN|END)|[A-Za-z0-9_]+=[A-Za-z0-9_.:+~,-]{0,200}")

LEITURA = r'''set -uo pipefail
echo DIAG_BEGIN
echo uptime_s=$(cut -d. -f1 /proc/uptime)
J() { journalctl --no-pager --since '2026-12-11 20:00:00 UTC' --until '2026-12-12 06:00:00 UTC' "$@"; }
K=$(J -k -o cat 2>/dev/null || true)
echo jan_oom_kill=$(printf '%s\n' "$K" | grep -c 'Out of memory: Killed process' || true)
echo jan_oom_mortos=$(printf '%s\n' "$K" | sed -n 's/.*Killed process [0-9]* (\([A-Za-z0-9_.-]*\)).*/\1/p' | sort | uniq -c | awk '{printf "%s:%s,", $2, $1}' | sed 's/,$//')
echo jan_oom_quem_pediu=$(printf '%s\n' "$K" | sed -n 's/.* \([A-Za-z0-9_.-]*\) invoked oom-killer.*/\1/p' | sort | uniq -c | awk '{printf "%s:%s,", $2, $1}' | sed 's/,$//')
echo jan_hung_task=$(printf '%s\n' "$K" | grep -c 'blocked for more than' || true)
echo jan_soft_lockup=$(printf '%s\n' "$K" | grep -c 'soft lockup' || true)
# Buracos no registro: intervalos de mais de 20 min sem nenhuma linha (sinal de travamento).
J -o short-unix 2>/dev/null | awk '{t=int($1); if (p && t-p>1200) printf "jan_buraco=%s_%dmin\n", strftime("%H%M",p,1), (t-p)/60; p=t}' | head -5
echo jan_unidades_iniciadas=$(J -o cat 2>/dev/null | sed -n 's/^Starting \(.*\)\.\.\.$/\1/p' | sed 's/[^A-Za-z0-9_. -]//g;s/ /_/g' | sort | uniq -c | sort -rn | head -8 | awk '{printf "%s:%s,", $2, $1}' | sed 's/,$//')
echo jan_pg_linhas=$(J -u postgresql-17 -o cat 2>/dev/null | grep -c . || true)
PGL=$(ls -1t /var/lib/pgsql/17/data/log/*.log 2>/dev/null | head -3)
echo pg_log_arquivos=$(printf '%s\n' "$PGL" | grep -c . || true)
if [ -n "$PGL" ]; then
  echo pg_log_fatal=$(cat $PGL | grep -c 'FATAL' || true)
  echo pg_log_conexoes=$(cat $PGL | grep -c 'connection authorized' || true)
  echo pg_log_autovacuum=$(cat $PGL | grep -c 'automatic vacuum\|automatic analyze' || true)
  echo pg_log_checkpoint=$(cat $PGL | grep -c 'checkpoint complete' || true)
  echo pg_log_sinal=$(cat $PGL | grep -c 'terminated by signal' || true)
fi
echo timers=$(systemctl list-timers --no-pager --no-legend 2>/dev/null | grep -o '[A-Za-z0-9_.-]*\.timer' | sed 's/\.timer$//' | tr '\n' ',' | sed 's/,$//')
echo mem_disp_mib=$(awk '/MemAvailable/{print int($2/1024)}' /proc/meminfo)
echo swap_usada_mib=$(awk '/SwapTotal/{t=$2}/SwapFree/{f=$2}END{print int((t-f)/1024)}' /proc/meminfo)
echo top_mem=$(ps -eo rss=,comm= --sort=-rss | head -5 | awk '{gsub(/[^A-Za-z0-9_.-]/,"",$2); printf "%s:%dM,", $2, $1/1024}' | sed 's/,$//')
echo DIAG_END
'''


def main():
    cfg = oci.config.from_file()
    require(cfg["region"] == "sa-saopaulo-1", "Regiao inesperada.")
    comp = os.environ["TENANCY"]
    compute = oci.core.ComputeClient(cfg, **OPTS)
    vm, vnic = vm_e_vnic(cfg, comp, "diztudo-micro-2")
    ip = vnic.public_ip
    print("porta22=" + diagnostico_22(ip), flush=True)
    vm = compute.get_instance(vm.id).data
    print("estado=" + vm.lifecycle_state, flush=True)
    print("FASE=leitura", flush=True)
    time.sleep(20)
    lines = executar(ip, FP_M2, LEITURA, SAFE, timeout=240)
    v = dict(l.split("=", 1) for l in lines if "=" in l and SAFE.fullmatch(l))
    print("DIAG_SOMENTE_LEITURA=1", flush=True)


if __name__ == "__main__":
    try:
        main()
    except RuntimeError as exc:
        print("::error::" + str(exc)); sys.exit(1)
    except oci.exceptions.ServiceError as exc:
        print("::error::OCI status=" + str(exc.status) + " code=" + str(exc.code)); sys.exit(1)
    except Exception as exc:
        print("::error::Execucao interrompida: " + type(exc).__name__); sys.exit(1)
