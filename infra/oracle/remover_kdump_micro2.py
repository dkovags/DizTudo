"""PD0031: remove a reserva de memória do kdump (crashkernel) na micro-2 e reinicia uma vez.

Aprovado pelo Diego no chat em 11/12/2026 ("F1 e tirar o kdump"). A reserva crashkernel=1G-64G:448M
deixa só 498 MiB de MemTotal numa VM de 1 GB. Passos: desativa o serviço kdump, impede que o kdump
recoloque a reserva (auto_reset_crashkernel no), retira o argumento de todas as entradas de boot e do
/etc/default/grub (com cópia), agenda um reinício normal do sistema operacional (não forçado) e
confere, com a mesma chave de host fixada, uptime, ausência da reserva, memória e PostgreSQL ativo.
Não mexe em rede, pacotes, PostgreSQL, micro-1, Neon ou cPanel. Não repete o reinício.
"""
import re
import sys
import time

from diagnostico_pacotes_pg17 import executar

APLICAR = r'''set -euo pipefail
export LC_ALL=C
echo DIAG_BEGIN
awk '{printf "antes_uptime_seconds=%d\n",$1}' /proc/uptime
awk '/^MemTotal:/{printf "antes_mem_total_mib=%d\n",$2/1024}' /proc/meminfo
if grep -q 'crashkernel=' /proc/cmdline; then echo antes_cmdline_crashkernel=1; else echo antes_cmdline_crashkernel=0; fi
echo "antes_crash_size_mib=$(( $(cat /sys/kernel/kexec_crash_size 2>/dev/null || echo 0) / 1048576 ))"
if pgrep -x dnf >/dev/null || pgrep -x rpm >/dev/null; then echo "::pacotes_em_uso"; exit 3; fi
stamp=/root/diztudo-kdump-$(date +%Y%m%d%H%M%S)
mkdir -p "$stamp"
cp -a /etc/default/grub "$stamp/" 2>/dev/null || true
cp -a /etc/kdump.conf "$stamp/" 2>/dev/null || true
grubby --info=ALL > "$stamp/grubby-antes.txt" 2>/dev/null || true
echo backup_feito=1
if systemctl list-unit-files kdump.service >/dev/null 2>&1; then
  systemctl disable --now kdump.service >/dev/null 2>&1 || true
fi
if systemctl is-enabled --quiet kdump.service 2>/dev/null; then echo kdump_enabled=1; else echo kdump_enabled=0; fi
if test -f /etc/kdump.conf; then
  sed -i -E '/^[[:space:]]*auto_reset_crashkernel[[:space:]]/d' /etc/kdump.conf
  printf 'auto_reset_crashkernel no\n' >> /etc/kdump.conf
  echo kdump_auto_reset=no
fi
grubby --update-kernel=ALL --remove-args=crashkernel
if test -f /etc/default/grub; then
  sed -i -E 's/[[:space:]]*crashkernel=[^[:space:]"]+//g' /etc/default/grub
fi
n=$(grubby --info=ALL 2>/dev/null | grep -c 'crashkernel=' || true); echo "grubby_crashkernel_restantes=$n"
n=$(grep -c 'crashkernel=' /etc/default/grub 2>/dev/null || true); echo "default_grub_crashkernel=$n"
echo "kernel_padrao=$(grubby --default-kernel 2>/dev/null | sed 's#.*/##' | tr -c 'A-Za-z0-9_.-\n' '_')"
test "$(grubby --info=ALL | grep -c 'crashkernel=' || true)" = 0
systemd-run --unit=diztudo-reboot-kdump --on-active=10 /usr/bin/systemctl reboot >/dev/null 2>&1
echo reinicio_agendado=1
echo DIAG_END
'''

CONFERIR = r'''set -u
export LC_ALL=C
echo DIAG_BEGIN
awk '{printf "uptime_seconds=%d\n",$1}' /proc/uptime
awk '/^MemTotal:/{printf "mem_total_mib=%d\n",$2/1024} /^MemAvailable:/{printf "ram_available_mib=%d\n",$2/1024} /^SwapTotal:/{printf "swap_mib=%d\n",$2/1024} /^SwapFree:/{printf "swap_free_mib=%d\n",$2/1024}' /proc/meminfo
if grep -q 'crashkernel=' /proc/cmdline; then echo cmdline_crashkernel=1; else echo cmdline_crashkernel=0; fi
echo "crash_size_mib=$(( $(cat /sys/kernel/kexec_crash_size 2>/dev/null || echo 0) / 1048576 ))"
if systemctl is-active --quiet kdump.service; then echo kdump_active=1; else echo kdump_active=0; fi
if systemctl is-enabled --quiet kdump.service 2>/dev/null; then echo kdump_enabled=1; else echo kdump_enabled=0; fi
for i in $(seq 1 30); do systemctl is-active --quiet postgresql-17 && break; sleep 2; done
if systemctl is-active --quiet postgresql-17; then echo service_active=1; else echo service_active=0; fi
if runuser -u postgres -- timeout 30 /usr/pgsql-17/bin/psql -X -w -At -d postgres -c 'select 1' 2>/dev/null | grep -qx 1; then echo psql_ok=1; else echo psql_ok=0; fi
echo "selinux=$(getenforce)"
journalctl -k -b --no-pager -q 2>/dev/null | awk 'tolower($0) ~ /out of memory|oom-kill|killed process/{n++} END{print "kernel_oom=" n+0}'
echo DIAG_END
'''

SAFE = re.compile(r"DIAG_(BEGIN|END)|[a-z0-9_]+=[A-Za-z0-9_.:+~-]{0,80}")

def main():
    lines, _ = executar(APLICAR, SAFE, timeout=300)
    values = dict(l.split("=", 1) for l in lines if "=" in l)
    if values.get("reinicio_agendado") != "1" or values.get("grubby_crashkernel_restantes") != "0":
        raise RuntimeError("Remocao da reserva nao confirmada; reinicio nao agendado.")
    pedido = time.monotonic()
    print("FASE=aguardando_reinicio", flush=True)
    time.sleep(75)
    prazo = pedido + 15 * 60
    while time.monotonic() < prazo:
        try:
            lines, _ = executar(CONFERIR, SAFE, timeout=180)
        except RuntimeError as exc:
            print("conferencia_pendente=" + re.sub(r"[^A-Za-z0-9_.-]", "_", str(exc))[:60], flush=True)
            time.sleep(30)
            continue
        values = dict(l.split("=", 1) for l in lines if "=" in l)
        up = int(values.get("uptime_seconds", "999999"))
        if up > time.monotonic() - pedido + 10:
            print("reinicio_ainda_nao_ocorreu=1", flush=True)
            time.sleep(20)
            continue
        checks = {"cmdline_crashkernel": "0", "crash_size_mib": "0", "kdump_active": "0",
                  "kdump_enabled": "0", "service_active": "1", "psql_ok": "1", "selinux": "Enforcing"}
        failed = [k for k, v in checks.items() if values.get(k) != v]
        if int(values.get("mem_total_mib", "0")) < 800:
            failed.append("mem_total_baixa")
        if failed:
            raise RuntimeError("Reinicio feito, mas com pendencias: " + ",".join(failed))
        print("KDUMP_REMOVIDO_E_REINICIO_CONFIRMADO=1", flush=True)
        return
    raise RuntimeError("Prazo encerrado sem confirmar o reinicio; nao repetir automaticamente.")

if __name__ == "__main__":
    try:
        main()
    except RuntimeError as exc:
        print("::error::" + str(exc)); sys.exit(1)
    except Exception as exc:
        print("::error::Execucao interrompida: " + type(exc).__name__); sys.exit(1)
