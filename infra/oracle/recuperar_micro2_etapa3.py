"""PD0031, etapa 3: reinício da micro-2 travada, aprovado pelo Diego no chat em 12/12/2026 ("Reiniciar").

1. Só age se a porta 22 da micro-2 continuar sem resposta (se responder, não reinicia).
2. SOFTRESET; se a porta 22 não voltar em 12 min, um único RESET (reinício forçado).
3. Depois, só leitura: confirma a chave de host, o PostgreSQL e as 7 bases, e procura no registro do
   boot anterior sinais de falta de memória. Imprime só contagens e nomes de processos.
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
SAFE = re.compile(r"DIAG_(BEGIN|END)|[A-Za-z0-9_]+=[A-Za-z0-9_.:+~,-]{0,120}")

LEITURA = r'''set -uo pipefail
echo DIAG_BEGIN
echo uptime_s=$(cut -d. -f1 /proc/uptime)
echo boots=$(journalctl --list-boots --no-pager 2>/dev/null | grep -c . || true)
P=$(journalctl -b -1 -k --no-pager -o cat 2>/dev/null || true)
echo prev_oom_kill=$(printf '%s\n' "$P" | grep -c 'Out of memory: Killed process' || true)
echo prev_oom_invocado=$(printf '%s\n' "$P" | grep -c 'invoked oom-killer' || true)
echo prev_hung_task=$(printf '%s\n' "$P" | grep -c 'blocked for more than' || true)
echo prev_oom_mortos=$(printf '%s\n' "$P" | sed -n 's/.*Killed process [0-9]* (\([A-Za-z0-9_.-]*\)).*/\1/p' | sort | uniq -c | awk '{printf "%s:%s,", $2, $1}' | sed 's/,$//')
echo prev_oom_quem_pediu=$(printf '%s\n' "$P" | sed -n 's/.* \([A-Za-z0-9_.-]*\) invoked oom-killer.*/\1/p' | sort | uniq -c | awk '{printf "%s:%s,", $2, $1}' | sed 's/,$//')
U=$(journalctl -b -1 --no-pager -o short-unix 2>/dev/null || true)
fim=$(printf '%s\n' "$U" | tail -1 | cut -d. -f1)
case "$fim" in ''|*[!0-9]*) echo prev_ultimo_registro_utc=desconhecido;; *) echo prev_ultimo_registro_utc=$(date -u -d "@$fim" +%Y%m%dT%H%M);; esac
echo prev_dnf_makecache_inicios=$(journalctl -b -1 -u dnf-makecache --no-pager -o cat 2>/dev/null | grep -c 'Starting dnf makecache' || true)
ult_dnf=$(journalctl -b -1 -u dnf-makecache --no-pager -o short-unix 2>/dev/null | grep 'Starting dnf makecache' | tail -1 | cut -d. -f1)
case "$ult_dnf" in ''|*[!0-9]*) echo prev_ultimo_dnf_makecache_utc=nenhum;; *) echo prev_ultimo_dnf_makecache_utc=$(date -u -d "@$ult_dnf" +%Y%m%dT%H%M);; esac
echo prev_pg_sinal9=$(journalctl -b -1 -u postgresql-17 --no-pager -o cat 2>/dev/null | grep -c 'signal 9' || true)
echo timers_ativos=$(systemctl list-timers --no-pager --no-legend 2>/dev/null | awk '{print $NF}' | sed 's/\.timer$//' | tr '\n' ',' | sed 's/,$//')
echo pg_ativo=$(systemctl is-active postgresql-17 2>/dev/null || true)
echo bases_ok=$(sudo -u postgres psql -XAtqc "select count(*) from pg_database where datname in ('central','q_fcc','q_grupo_a','q_grupo_b','q_cebraspe','q_cebraspe_antigas','q_fgv')" 2>/dev/null || echo erro)
echo mem_total_mib=$(awk '/MemTotal/{print int($2/1024)}' /proc/meminfo)
echo mem_disp_mib=$(awk '/MemAvailable/{print int($2/1024)}' /proc/meminfo)
echo swap_total_mib=$(awk '/SwapTotal/{print int($2/1024)}' /proc/meminfo)
echo shared_buffers=$(sudo -u postgres psql -XAtqc "show shared_buffers" 2>/dev/null | tr -d ' ' || echo erro)
echo max_connections=$(sudo -u postgres psql -XAtqc "show max_connections" 2>/dev/null || echo erro)
echo work_mem=$(sudo -u postgres psql -XAtqc "show work_mem" 2>/dev/null | tr -d ' ' || echo erro)
echo DIAG_END
'''


def porta_volta(ip, minutos):
    fim = time.monotonic() + minutos * 60
    while time.monotonic() < fim:
        estado = diagnostico_22(ip)
        if estado == "banner_ok":
            return True
        time.sleep(20)
    return False


def main():
    cfg = oci.config.from_file()
    require(cfg["region"] == "sa-saopaulo-1", "Regiao inesperada.")
    comp = os.environ["TENANCY"]
    compute = oci.core.ComputeClient(cfg, **OPTS)
    vm, vnic = vm_e_vnic(cfg, comp, "diztudo-micro-2")
    ip = vnic.public_ip
    print("FASE=verificacao_previa", flush=True)
    antes = diagnostico_22(ip)
    print("porta22_antes=" + antes, flush=True)
    reiniciou = False
    if antes != "banner_ok":
        time.sleep(30)
        antes = diagnostico_22(ip)
        print("porta22_antes_2=" + antes, flush=True)
    if antes == "banner_ok":
        print("micro2_respondeu_sem_reinicio=1", flush=True)
    else:
        print("FASE=softreset", flush=True)
        r = compute.instance_action(vm.id, "SOFTRESET", opc_retry_token="diztudo-pd0031-etapa3-softreset-20261212")
        print("softreset_aceito=" + str(r.status), flush=True)
        reiniciou = True
        time.sleep(60)
        if porta_volta(ip, 12):
            print("voltou_apos=softreset", flush=True)
        else:
            print("FASE=reset", flush=True)
            r = compute.instance_action(vm.id, "RESET", opc_retry_token="diztudo-pd0031-etapa3-reset-20261212")
            print("reset_aceito=" + str(r.status), flush=True)
            time.sleep(60)
            require(porta_volta(ip, 15), "A micro-2 nao voltou nem apos o reinicio forcado.")
            print("voltou_apos=reset", flush=True)
    vm = compute.get_instance(vm.id).data
    print("estado=" + vm.lifecycle_state, flush=True)
    print("FASE=leitura", flush=True)
    time.sleep(20)
    lines = executar(ip, FP_M2, LEITURA, SAFE, timeout=240)
    v = dict(l.split("=", 1) for l in lines if "=" in l and SAFE.fullmatch(l))
    require(v.get("pg_ativo") == "active", "PostgreSQL da micro-2 nao esta ativo.")
    require(v.get("bases_ok") == "7", "As 7 bases nao foram encontradas na micro-2.")
    if reiniciou:
        require(int(v.get("uptime_s", "999999")) < 3600, "Reinicio nao comprovado pelo uptime.")
    print("MICRO2_RECUPERADA_OK=1", flush=True)


if __name__ == "__main__":
    try:
        main()
    except RuntimeError as exc:
        print("::error::" + str(exc)); sys.exit(1)
    except oci.exceptions.ServiceError as exc:
        print("::error::OCI status=" + str(exc.status) + " code=" + str(exc.code)); sys.exit(1)
    except Exception as exc:
        print("::error::Execucao interrompida: " + type(exc).__name__); sys.exit(1)
