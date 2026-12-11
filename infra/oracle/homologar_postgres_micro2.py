"""PD0031: homologação local (seção 7.3 do handoff) do PostgreSQL 17 na micro-2.

Sem alteração persistente: lê parâmetros, confirma que TCP é recusado pelo pg_hba, mede RAM, swap,
pressão de memória e disco em repouso e sob carga controlada (consultas temporárias em 6 sessões por
60 s, sem criar tabelas, papéis ou bases) e confere a resposta do SSH durante e depois da carga.
"""
import re
import subprocess
import sys
import time

from diagnostico_pacotes_pg17 import executar

REMOTE = r'''set -u
export LC_ALL=C
echo DIAG_BEGIN
mem() {
  awk -v t="$1" '/^MemAvailable:/{printf "%s_ram_available_mib=%d\n",t,$2/1024} /^SwapFree:/{printf "%s_swap_free_mib=%d\n",t,$2/1024}' /proc/meminfo
  awk -v t="$1" '/^full /{for(i=2;i<=NF;i++)if($i~/^avg10=/){sub(/^avg10=/,"",$i);print t"_memory_full_avg10="$i}}' /proc/pressure/memory 2>/dev/null
  ps -C postgres -o rss= | awk -v t="$1" '{s+=$1} END{printf "%s_postgres_rss_mib=%d\n",t,s/1024}'
}
banner() { if timeout 5 bash -c 'exec 3<>/dev/tcp/127.0.0.1/22; head -c 4 <&3' 2>/dev/null | grep -q '^SSH-'; then echo "$1_ssh_banner=1"; else echo "$1_ssh_banner=0"; fi; }
psql_local() { runuser -u postgres -- timeout 150 /usr/pgsql-17/bin/psql -X -w -At -v ON_ERROR_STOP=1 -d postgres "$@"; }
awk '{printf "uptime_seconds=%d\n",$1}' /proc/uptime
awk '/^MemTotal:/{printf "mem_total_mib=%d\n",$2/1024}' /proc/meminfo
df -BM --output=avail / | awk 'NR==2{gsub(/M/,"");print "root_free_mib="$1}'
du -sm /var/lib/pgsql/17/data 2>/dev/null | awk '{print "pgdata_mib="$1}'
if systemctl is-active --quiet postgresql-17; then echo service_active=1; else echo service_active=0; fi
if systemctl is-enabled --quiet postgresql-17; then echo service_enabled=1; else echo service_enabled=0; fi
echo "selinux=$(getenforce)"
psql_local -c "select 'server_version='||current_setting('server_version');"
psql_local -c "select 'param_'||name||'='||current_setting(name) from pg_settings where name in ('ssl','password_encryption','shared_buffers','work_mem','maintenance_work_mem','max_connections','listen_addresses','effective_cache_size') order by name;"
psql_local -c "select 'hba_regras='||count(*)||chr(10)||'hba_erros='||count(*) filter (where error is not null) from pg_hba_file_rules;"
psql_local -c "select 'hba_tcp_aceitas='||count(*) from pg_hba_file_rules where type like 'host%' and auth_method <> 'reject';"
psql_local -c "select 'pg_trgm_disponivel='||count(*) from pg_available_extensions where name='pg_trgm';"
psql_local -c "select 'pg_trgm_instalada_postgres='||count(*) from pg_extension where extname='pg_trgm';"
if runuser -u postgres -- timeout 15 /usr/pgsql-17/bin/psql -X -w -At -h 127.0.0.1 -d postgres -c 'select 1' >/dev/null 2>&1; then echo tcp_loopback_rejeitado=0; else echo tcp_loopback_rejeitado=1; fi
ss -H -ltn 'sport = :5432' | awk '{print $4}' | awk '$1 ~ /^(127\.0\.0\.1|\[::1\]):5432$/{ok++} END{print "listeners_loopback=" ok+0; print "listeners_total=" NR}'
if openssl x509 -in /var/lib/pgsql/17/data/server.crt -noout -checkend 2592000 >/dev/null 2>&1; then echo tls_cert_valido_30d=1; else echo tls_cert_valido_30d=0; fi
openssl x509 -in /var/lib/pgsql/17/data/server.crt -noout -enddate 2>/dev/null | awk -F= '{gsub(/ /,"_",$2); print "tls_cert_validade="$2}'
journalctl -k -b --no-pager -q 2>/dev/null | awk 'tolower($0) ~ /out of memory|oom-kill|killed process/{n++} END{print "antes_kernel_oom=" n+0}'
mem repouso
banner repouso
# Carga controlada: 6 sessões, 60 s, ordenação com spill em arquivo temporário (work_mem=1MB).
start=$(date +%s)
for i in 1 2 3 4 5 6; do
  ( end=$((start+60)); n=0; while [ "$(date +%s)" -lt "$end" ]; do
      psql_local -c "select count(*) from (select md5(g::text) m from generate_series(1,60000) g order by m) s;" >/dev/null 2>&1 && n=$((n+1))
    done; echo "$n" > /run/diztudo-homolog-$i ) &
done
for t in 15 30 45; do sleep 15; mem "carga_${t}s"; banner "carga_${t}s"; done
wait
total=0; for i in 1 2 3 4 5 6; do total=$((total+$(cat /run/diztudo-homolog-$i 2>/dev/null || echo 0))); rm -f /run/diztudo-homolog-$i; done
echo "carga_consultas_ok=$total"
echo "carga_segundos=$(( $(date +%s) - start ))"
psql_local -c "select 'temp_files_postgres='||temp_files||chr(10)||'temp_mib_postgres='||(temp_bytes/1048576) from pg_stat_database where datname='postgres';"
sleep 20
mem depois
banner depois
journalctl -k -b --no-pager -q 2>/dev/null | awk 'tolower($0) ~ /out of memory|oom-kill|killed process/{n++} END{print "depois_kernel_oom=" n+0}'
if systemctl is-active --quiet postgresql-17; then echo depois_service_active=1; else echo depois_service_active=0; fi
echo DIAG_END
'''

SAFE = re.compile(r"DIAG_(BEGIN|END)|[a-z0-9_]+=[A-Za-z0-9_.:+~-]{0,60}")

def main():
    def nova_conexao(cmd):
        # Nova sessão SSH, com a mesma chave de host fixada, logo após a carga.
        t0 = time.monotonic()
        res = subprocess.run(cmd[:-1] + ["true"], capture_output=True, text=True, timeout=60)
        print("ssh_nova_conexao_rc=" + str(res.returncode))
        print("ssh_nova_conexao_ms=" + str(int((time.monotonic() - t0) * 1000)))
        return res
    lines, r = executar(REMOTE, SAFE, timeout=600, depois=nova_conexao)
    values = dict(l.split("=", 1) for l in lines if "=" in l)
    checks = {
        "service_active": "1", "service_enabled": "1", "selinux": "Enforcing", "param_ssl": "on",
        "param_password_encryption": "scram-sha-256", "param_listen_addresses": "localhost",
        "param_max_connections": "15", "param_shared_buffers": "128MB", "param_work_mem": "1MB",
        "param_maintenance_work_mem": "32MB", "hba_erros": "0", "hba_tcp_aceitas": "0",
        "pg_trgm_disponivel": "1", "tcp_loopback_rejeitado": "1", "depois_service_active": "1",
        "depois_ssh_banner": "1",
    }
    failed = [k for k, v in checks.items() if values.get(k) != v]
    if values.get("antes_kernel_oom") != values.get("depois_kernel_oom"):
        failed.append("kernel_oom_durante_carga")
    if r.returncode != 0:
        failed.append("ssh_nova_conexao")
    if failed:
        print("::error::Homologacao local com pendencias: " + ",".join(failed))
        sys.exit(1)
    print("HOMOLOGACAO_LOCAL_OK=1")

if __name__ == "__main__":
    try:
        main()
    except RuntimeError as exc:
        print("::error::" + str(exc)); sys.exit(1)
    except Exception as exc:
        print("::error::Homologacao interrompida: " + type(exc).__name__); sys.exit(1)
