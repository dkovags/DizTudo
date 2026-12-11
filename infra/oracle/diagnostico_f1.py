"""Diagnóstico F1. Somente comandos fixos de leitura nas duas AMD autorizadas.
Não habilita plugins, não altera sudoers, chaves, IAM, rede ou serviços.
"""
import os, sys, time, re
import oci

NR = oci.retry.NoneRetryStrategy()
NAMES = ("diztudo-micro-1", "diztudo-micro-2")
M = oci.compute_instance_agent.models
# Não imprimir hostnames, IPs, nomes de serviços de terceiros, variáveis ou arquivos de configuração.
PROBE = r"""#!/bin/bash
set -u
export LC_ALL=C
exec 2>/dev/null
echo DIAG_BEGIN
if [ "$(id -u)" = 0 ] || sudo -n true >/dev/null 2>&1; then echo admin=1; else echo admin=0; fi
. /etc/os-release
case "$ID" in ol|ubuntu|debian|centos|rocky|almalinux|rhel) echo "os=$ID";; *) echo os=other;; esac
case "$VERSION_ID" in *[!0-9.]*) echo version=unknown;; *) echo "version=$VERSION_ID";; esac
awk '/^MemTotal:/{printf "ram_mib=%d\n",$2/1024} /^MemAvailable:/{printf "ram_available_mib=%d\n",$2/1024} /^SwapTotal:/{printf "swap_mib=%d\n",$2/1024}' /proc/meminfo
df -BM --output=size,avail / | awk 'NR==2 {gsub(/M/,""); print "root_mib="$1; print "root_free_mib="$2}'
lsblk -b -dn -o TYPE,SIZE | awk '$1=="disk"{s+=$2} END{printf "disk_mib=%d\n",s/1048576}'
nproc | awk '{print "cpu_visible="$1}'
for name in psql pg_dump pg_restore php python3 pdftotext git; do
    if command -v "$name" >/dev/null 2>&1; then echo "$name=1"; else echo "$name=0"; fi
done
if command -v systemctl >/dev/null 2>&1; then
    systemctl list-units --type=service --state=running --no-legend --no-pager | awk 'END{print "running_services=" NR}'
    if systemctl list-units --type=service --state=running --no-legend --no-pager | grep -qiE 'postgresql'; then echo postgres_running=1; else echo postgres_running=0; fi
fi
echo DIAG_END
"""
FIELDS={"admin","os","version","ram_mib","ram_available_mib","swap_mib","root_mib","root_free_mib","disk_mib","cpu_visible","psql","pg_dump","pg_restore","php","python3","pdftotext","git","running_services","postgres_running"}
def sanitized(raw):
    result={}
    for line in (raw or "").splitlines():
        k,sep,v=line.partition("=")
        if not sep or k not in FIELDS: continue
        if k=="os" and v in ("ol","ubuntu","debian","centos","rocky","almalinux","rhel","other"):
            result[k]=v
        elif k=="version" and re.fullmatch(r"[0-9.]{1,15}|unknown",v):
            result[k]=v
        elif k not in ("os","version") and re.fullmatch(r"[0-9]{1,12}",v):
            result[k]=v
    return result
def main():
    cfg=oci.config.from_file()
    if cfg["region"]!="sa-saopaulo-1" or cfg["region"]!=os.environ["REGIAO"]:
        raise RuntimeError("Região inesperada.")
    root=os.environ["TENANCY"]
    compute=oci.core.ComputeClient(cfg,timeout=(10,35),retry_strategy=NR)
    agent=oci.compute_instance_agent.ComputeInstanceAgentClient(cfg,timeout=(10,35),retry_strategy=NR)
    rows=oci.pagination.list_call_get_all_results(compute.list_instances,root).data
    pending={}
    failed=False
    for name in NAMES:
        v=[i for i in rows if i.display_name==name and i.lifecycle_state!="TERMINATED"]
        if len(v)!=1 or v[0].shape!="VM.Standard.E2.1.Micro" or v[0].lifecycle_state!="RUNNING":
            print(name+": identidade/estado não confirmado");failed=True;continue
        vm=v[0]
        print(name+": RUNNING; AMD confirmada.")
        config=vm.agent_config
        if config and (config.are_all_plugins_disabled or config.is_management_disabled):
            print(name+": gerenciamento pelo agente desabilitado; nenhuma alteração de permissões.");failed=True;continue
        plugins=[p for p in (config.plugins_config if config else []) or [] if p.name=="Compute Instance Run Command"]
        if any(p.desired_state=="DISABLED" for p in plugins):
            print(name+": Run Command desabilitado; preservado.");failed=True;continue
        try:
            req=M.CreateInstanceAgentCommandDetails(
                compartment_id=root,display_name="DizTudo F1 diagnostico somente leitura",
                execution_time_out_in_seconds=120,
                target=M.InstanceAgentCommandTarget(instance_id=vm.id),
                content=M.InstanceAgentCommandContent(source=M.InstanceAgentCommandSourceViaTextDetails(text=PROBE),
                    output=M.InstanceAgentCommandOutputViaTextDetails()))
            cmd=agent.create_instance_agent_command(req,retry_strategy=NR).data
            pending[name]=(vm.id,cmd.id)
            print(name+": diagnóstico solicitado ao agente.")
        except (oci.exceptions.ServiceError,oci.exceptions.RequestException) as e:
            print(name+": acesso pelo agente indisponível: "+str(getattr(e,"code",type(e).__name__)));failed=True
    deadline=time.monotonic()+180
    while pending and time.monotonic()<deadline:
        for name,(vid,cid) in list(pending.items()):
            try:
                x=agent.get_instance_agent_command_execution(cid,vid,retry_strategy=NR).data
                state=x.lifecycle_state
                if state in ("ACCEPTED","IN_PROGRESS","PENDING","CREATING"): continue
                result=sanitized(getattr(x.content,"text",None))
                print(name+": estado do comando="+str(state))
                if state=="SUCCEEDED" and getattr(x.content,"exit_code",None)==0 and {"admin","ram_mib","root_mib"}<=result.keys():
                    print(name+": DIAG_CONFIRMADO "+str(result))
                else:
                    failed=True
                    print(name+": diagnóstico não confirmado; nenhum serviço instalado.")
                del pending[name]
            except oci.exceptions.ServiceError as e:
                if e.status==404: continue
                print(name+": consulta do comando bloqueada: "+str(e.code));failed=True;del pending[name]
            except oci.exceptions.RequestException:
                print(name+": consulta sem resposta.");failed=True;del pending[name]
        if pending: time.sleep(10)
    for name in pending: print(name+": agente não respondeu no prazo; nenhuma preparação confirmada.")
    if pending or failed: sys.exit(1)
if __name__=="__main__":
    try: main()
    except (RuntimeError,oci.exceptions.ServiceError,oci.exceptions.RequestException) as e:
        print("::warning::F1: "+(str(e) if isinstance(e,RuntimeError) else str(getattr(e,"code",type(e).__name__))))
        sys.exit(1)
