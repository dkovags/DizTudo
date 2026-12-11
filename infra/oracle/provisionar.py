"""Provisionamento limitado ao Always Free. Nenhuma operação de exclusão ou resize."""
import json
import os
import re
import subprocess
import time

ARM = "VM.Standard.A1.Flex"
AMD = "VM.Standard.E2.1.Micro"
TARGETS = (
    ("diztudo-bd", ARM),
    ("diztudo-processamento", ARM),
    ("diztudo-micro-1", AMD),
    ("diztudo-micro-2", AMD),
)
BOOT = 50
CAPS = {"cores": 2, "memory": 12, "micro": 2, "storage": 200}
LIMITS = {
    "cores": ("compute", "standard-a1-core-count"),
    "memory": ("compute", "standard-a1-memory-count"),
    "micro": ("compute", "standard-e2-micro-core-count"),
    "storage": ("block-storage", "total-storage-gb"),
}
DEAD = {"TERMINATED"}

class OCIError(Exception):
    def __init__(self, code, category):
        super().__init__(code + " (" + category + ")")
        self.category = category

def error_category(raw):
    m = re.search(r'"code"\s*:\s*"([^"]+)"', raw)
    code = m.group(1) if m else "CLIError"
    if "out of host capacity" in raw.lower() or code == "OutOfHostCapacity":
        return OCIError(code, "capacidade")
    if code in ("LimitExceeded", "QuotaExceeded"):
        return OCIError(code, "cota")
    return OCIError(code, "inconclusivo")

def oci(*args):
    # Nunca imprimir argumentos, stdout de inventário ou stderr bruto.
    # A criação pode demorar mais que uma consulta. Não repetir resposta ambígua.
    timeout = 120 if args[:3] == ("compute", "instance", "launch") else 50
    try:
        p = subprocess.run(["oci", "--output", "json", "--max-retries", "0", *args],
                           capture_output=True, text=True, timeout=timeout)
    except subprocess.TimeoutExpired:
        raise OCIError("Timeout", "inconclusivo") from None
    if p.returncode:
        raise error_category(p.stderr + p.stdout)
    try:
        return json.loads(p.stdout)["data"]
    except (ValueError, KeyError, TypeError):
        raise OCIError("RespostaInvalida", "inconclusivo") from None

def unique(rows, name, key="display-name"):
    matches = [r for r in rows if r.get(key) == name and r.get("lifecycle-state") not in DEAD]
    if len(matches) > 1:
        raise RuntimeError("Recursos duplicados: " + name + ". Nenhuma criação adicional.")
    return matches[0] if matches else None

def status(instances):
    return {name: unique(instances, name) for name, _ in TARGETS}

def fits(usage, available, shape):
    need = {"storage": BOOT, **({"cores": 1, "memory": 6} if shape == ARM else {"micro": 1})}
    return all(usage[k] + n <= CAPS[k] and available[k] >= n for k,n in need.items())

def verify_shape(vm, shape):
    if vm["shape"] != shape:
        raise RuntimeError("Instância existente com shape diferente; preservar e revisar manualmente.")
    if shape == ARM:
        cfg = vm.get("shape-config") or {}
        if cfg.get("ocpus") != 1 or cfg.get("memory-in-gbs") != 6:
            raise RuntimeError("Ampere existente fora de 1 OCPU/6 GB; não redimensionar automaticamente.")

def limits(compartment, ads):
    usage = {k: 0 for k in LIMITS}
    avail = {}
    for ad in ads:
        avail[ad] = {}
        for k, (service, limit) in LIMITS.items():
            d = oci("limits", "resource-availability", "get", "-c", compartment,
                    "--service-name", service, "--limit-name", limit, "--availability-domain", ad)
            used, free = d.get("used"), d.get("available")
            if not isinstance(used, (int,float)) or not isinstance(free, (int,float)) or used < 0:
                raise RuntimeError("Uso/cota não verificável: " + k + ". Provisionamento bloqueado.")
            usage[k] += used
            avail[ad][k] = free
    return usage, avail

def network(c):
    v = unique(oci("network", "vcn", "list", "-c", c, "--all"), "diztudo-rede")
    if not v:
        v = oci("network", "vcn", "create", "-c", c, "--display-name", "diztudo-rede",
                "--cidr-blocks", '["10.0.0.0/16"]', "--dns-label", "diztudo")
        raise RuntimeError("VCN criada; próxima rodada confirma disponibilidade antes de prosseguir.")
    if v["lifecycle-state"] != "AVAILABLE":
        raise RuntimeError("VCN ainda não disponível.")
    vid = v["id"]
    g = unique(oci("network", "internet-gateway", "list", "-c", c, "--vcn-id", vid, "--all"), "diztudo-igw")
    if not g:
        oci("network", "internet-gateway", "create", "-c", c, "--vcn-id", vid,
            "--display-name", "diztudo-igw", "--is-enabled", "true")
        raise RuntimeError("Gateway criado; confirmar na próxima rodada.")
    if g["lifecycle-state"] != "AVAILABLE" or not g["is-enabled"]:
        raise RuntimeError("Gateway existente indisponível; não alterar automaticamente.")
    sub = unique(oci("network", "subnet", "list", "-c", c, "--vcn-id", vid, "--all"), "diztudo-publica")
    rt = sub["route-table-id"] if sub else v["default-route-table-id"]
    routes = oci("network", "route-table", "get", "--rt-id", rt)["route-rules"]
    defaults = [r for r in routes if r.get("destination") == "0.0.0.0/0" or r.get("cidr-block") == "0.0.0.0/0"]
    if not defaults:
        if routes:
            raise RuntimeError("Tabela de rotas não vazia sem rota padrão; revisão manual necessária.")
        oci("network", "route-table", "update", "--rt-id", rt, "--force", "--route-rules",
            json.dumps([{"destination":"0.0.0.0/0","destinationType":"CIDR_BLOCK","networkEntityId":g["id"]}]))
    elif len(defaults)!=1 or defaults[0].get("network-entity-id")!=g["id"]:
        raise RuntimeError("Rota padrão existente não corresponde ao gateway autorizado.")
    if not sub:
        oci("network", "subnet", "create", "-c", c, "--vcn-id", vid, "--cidr-block", "10.0.0.0/24",
            "--display-name", "diztudo-publica", "--dns-label", "publica")
        raise RuntimeError("Sub-rede criada; confirmar na próxima rodada.")
    if sub["lifecycle-state"]!="AVAILABLE" or sub.get("prohibit-public-ip-on-vnic"):
        raise RuntimeError("Sub-rede indisponível para o provisionamento autorizado.")
    return sub

def list_instances(c):
    return oci("compute", "instance", "list", "-c", c, "--all")

def launch(c, ad, sub, name, shape):
    images = oci("compute", "image", "list", "-c", c, "--operating-system", "Oracle Linux",
                 "--operating-system-version", "9", "--shape", shape, "--sort-by", "TIMECREATED", "--sort-order", "DESC", "--limit", "1")
    if not images:
        raise RuntimeError("Imagem Oracle Linux 9 compatível não localizada.")
    args = ["compute","instance","launch","-c",c,"--availability-domain",ad,"--display-name",name,
            "--shape",shape,"--image-id",images[0]["id"],"--subnet-id",sub["id"],"--assign-public-ip","true",
            "--boot-volume-size-in-gbs",str(BOOT),"--ssh-authorized-keys-file","infra/oracle/diztudo-bd.pub"]
    if shape == ARM:
        args += ["--shape-config",'{"ocpus":1,"memoryInGBs":6}']
    return oci(*args)

def run():
    c = os.environ["TENANCY"]
    region = os.environ["REGIAO"]
    regions = oci("iam","region-subscription","list","--all")
    if not any(r.get("region-name")==region and r.get("is-home-region") is True for r in regions):
        raise RuntimeError("São Paulo não confirmada como região principal; não criar.")
    ads = [r["name"] for r in oci("iam","availability-domain","list","-c",c)]
    if not ads:
        raise RuntimeError("Nenhum domínio de disponibilidade.")
    deadline = time.monotonic()+8*60
    while time.monotonic()<deadline:
        vms = status(list_instances(c))
        for name,shape in TARGETS:
            vm=vms[name]
            if vm: verify_shape(vm,shape)
            print(name+": "+(vm["lifecycle-state"] if vm else "ausente"),flush=True)
        if all(v and v["lifecycle-state"]=="RUNNING" for v in vms.values()):
            print("Quatro máquinas RUNNING.")
            with open(os.environ["GITHUB_OUTPUT"],"a") as f: f.write("complete=true\n")
            return
        if any(v and v["lifecycle-state"] in ("PROVISIONING","STARTING","TERMINATING","CREATING_IMAGE") for v in vms.values()):
            print("Instância em transição; aguardar próxima rodada para conferir uso real.")
            return
        sub=network(c)
        allowed=[ad for ad in ads if not sub.get("availability-domain") or sub["availability-domain"]==ad]
        # A1 sempre primeiro, AMD depois, inclusive quando as A1 falharem por capacidade.
        for name,shape in TARGETS:
            if time.monotonic()>=deadline: return
            if status(list_instances(c))[name]: continue
            usage,avail=limits(c,ads)
            print("Uso confirmado (OCPU A1 / GB RAM A1 / Micro / GB disco): "+str([usage[k] for k in LIMITS]))
            for ad in allowed:
                if not fits(usage,avail[ad],shape): continue
                print("Tentando "+name+" ("+shape+", 50 GB)")
                try:
                    vm=launch(c,ad,sub,name,shape)
                except OCIError as e:
                    print(name+": "+str(e))
                    if e.category not in ("capacidade","cota"):
                        raise  # resposta ambígua: não repetir criação na rodada
                    continue
                print(name+": criação aceita; confirmar inventário e cotas antes da próxima VM.")
                # Uma criação por rodada evita que a latência de atualização das cotas cause excedentes.
                return
            else:
                print(name+": sem capacidade ou margem gratuita verificável.")
        remaining=deadline-time.monotonic()
        if remaining<180: return
        time.sleep(180)

if __name__=="__main__":
    try:
        run()
    except (OCIError,RuntimeError,KeyError) as e:
        print("::warning::Provisionamento interrompido com segurança: "+str(e))
        raise SystemExit(1) from None
