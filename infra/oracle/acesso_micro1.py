"""PD0031: verificação de acesso e inventário da micro-1, somente leitura (aprovada pelo Diego em 11/12/2026).

A micro-1 é a antiga Systems, com chave SSH desconhecida. Este script:
1. lê na OCI a identidade da VM, as chaves dos metadados, os plugins do agente, a imagem, a rede e o volume;
2. tenta o SSH com a chave versionada (diztudo-bd.pub) e, se entrar, roda um inventário fixo de leitura.
Não altera a VM, o agente, a rede, o Neon nem o cPanel. Não imprime IPs, nomes de host, usuários ou conteúdo de
arquivos; só campos saneados. As impressões digitais das chaves de host são públicas e servem para fixá-las depois.
"""
import ipaddress
import os
from pathlib import Path
import re
import socket
import subprocess
import sys
import tempfile

import oci

NAME = "diztudo-micro-1"
OUTRA = "diztudo-micro-2"
ROOT = Path(__file__).resolve().parent
NR = oci.retry.NoneRetryStrategy()

REMOTE = r'''set -u
export LC_ALL=C
exec 2>/dev/null
echo DIAG_BEGIN
if [ "$(id -u)" = 0 ]; then echo root_shell=1; else echo root_shell=0; fi
. /etc/os-release
case "$ID" in ol|ubuntu|debian|centos|rocky|almalinux|rhel|fedora) echo "os=$ID";; *) echo os=outro;; esac
case "$VERSION_ID" in *[!0-9.]*) echo os_versao=desconhecida;; *) echo "os_versao=$VERSION_ID";; esac
uname -m | awk '{print "arquitetura="$1}'
awk '{printf "uptime_dias=%d\n",$1/86400}' /proc/uptime
awk '/^MemTotal:/{printf "ram_mib=%d\n",$2/1024} /^MemAvailable:/{printf "ram_livre_mib=%d\n",$2/1024} /^SwapTotal:/{printf "swap_mib=%d\n",$2/1024} /^SwapFree:/{printf "swap_livre_mib=%d\n",$2/1024}' /proc/meminfo
grep -o 'crashkernel=[^ ]*' /proc/cmdline | head -1 | awk '{print "kdump_reserva=1"}'
nproc | awk '{print "cpu_visivel="$1}'
# Disco: tamanho do disco, soma das partições e espaço não particionado (para saber se a ampliação chegou dentro).
lsblk -b -dn -o NAME,TYPE,SIZE | awk '$2=="disk"{n++; s+=$3} END{printf "discos=%d\ndisco_mib=%d\n",n,s/1048576}'
d=$(lsblk -b -dn -o NAME,TYPE | awk '$2=="disk"{print $1; exit}')
lsblk -b -n -o TYPE,SIZE "/dev/$d" | awk '$1=="part"{s+=$2; n++; if($2>m)m=$2} END{printf "particoes=%d\nparticoes_mib=%d\nmaior_particao_mib=%d\n",n,s/1048576,m/1048576}'
df -BM --output=size,avail,fstype / | awk 'NR==2{gsub(/M/,""); print "raiz_mib="$1; print "raiz_livre_mib="$2; print "raiz_fs="$3}'
if command -v pvs >/dev/null && pvs --noheadings >/dev/null 2>&1 && [ -n "$(pvs --noheadings)" ]; then
  echo lvm=1
  pvs --noheadings --units m --nosuffix -o pv_size,pv_free | awk '{s+=$1; f+=$2} END{printf "lvm_pv_mib=%d\nlvm_pv_livre_mib=%d\n",s,f}'
  vgs --noheadings --units m --nosuffix -o vg_free | awk '{f+=$1} END{printf "lvm_vg_livre_mib=%d\n",f}'
else echo lvm=0; fi
for p in /home /opt /srv /var/www /var/lib/docker /var/lib/mysql /var/lib/pgsql /var/lib/postgresql /root; do
  k=$(echo "$p" | tr '/' '_' | sed 's/^_//'); if [ -d "$p" ]; then echo "uso_${k}_mib=$(du -smx "$p" | awk '{print $1}')"; fi
done
for n in psql pg_dump php pdftotext git python3 curl docker podman nginx httpd mysql mariadb node npm java crontab firewall-cmd ufw; do
  k=$(echo "$n" | tr -- '-' '_'); if command -v "$n" >/dev/null; then echo "tem_$k=1"; else echo "tem_$k=0"; fi
done
command -v php >/dev/null && php -r 'echo "php_versao=".PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION."\n";'
command -v psql >/dev/null && psql --version | awk '{print $3}' | tr -c '0-9.\n' '_' | awk '{print "psql_versao="$1}'
# Serviços em execução: só nomes de uma lista conhecida; o resto é contado.
CONHECIDOS="sshd ssh crond cron chronyd chrony firewalld ufw iscsid rsyslog systemd-journald systemd-logind systemd-udevd systemd-resolved systemd-networkd systemd-timesyncd NetworkManager dbus dbus-broker polkit auditd tuned rngd irqbalance kdump atd getty@tty1 serial-getty@ttyS0 oracle-cloud-agent oracle-cloud-agent-updater ocid oswatcher unified-monitoring-agent snapd multipathd packagekit networkd-dispatcher unattended-upgrades udisks2 accounts-daemon ModemManager qemu-guest-agent user@1000 user@0 dnf-makecache gssproxy sssd nginx httpd apache2 docker containerd podman mysqld mariadb mysql postgresql postgresql-17 postgresql-16 postgresql-15 postgresql-14 postgresql-13 redis redis-server php-fpm php8.1-fpm php8.2-fpm php8.3-fpm fail2ban cockpit tailscaled cloudflared wg-quick@wg0 n8n pm2-root pm2-opc pm2-ubuntu caddy traefik"
outros=0
for u in $(systemctl list-units --type=service --state=running --no-legend --no-pager --plain | awk '{print $1}' | sed 's/\.service$//'); do
  if echo " $CONHECIDOS " | grep -q " $u "; then k=$(echo "$u" | tr -c 'A-Za-z0-9\n' '_'); echo "servico_$k=1"; else outros=$((outros+1)); fi
done
echo "servicos_outros=$outros"
systemctl list-timers --all --no-legend --no-pager --plain | awk 'END{print "timers=" NR}'
if command -v docker >/dev/null; then echo "docker_conteineres_rodando=$(docker ps -q | wc -l)"; echo "docker_conteineres_total=$(docker ps -aq | wc -l)"; fi
if command -v podman >/dev/null; then echo "podman_conteineres_total=$(podman ps -aq | wc -l)"; fi
# Portas TCP escutando (só números) e quantas aceitam de fora do loopback.
ss -Hltn | awk '{n=split($4,a,":"); p=a[n]; print p}' | sort -un | head -30 | tr '\n' ' ' | awk '{gsub(/ $/,""); gsub(/ /,"_"); print "portas_tcp=" $0}'
ss -Hltn | awk '$4 !~ /^(127\.|\[::1\]|::1)/' | wc -l | awk '{print "portas_tcp_externas=" $1}'
# Tarefas agendadas: só contagens de linhas ativas.
c=0; for f in /etc/crontab /etc/cron.d/*; do [ -f "$f" ] && c=$((c+$(grep -cvE '^\s*(#|$|[A-Z_]+=)' "$f"))); done; echo "cron_sistema_linhas=$c"
c=0; for f in /var/spool/cron/* /var/spool/cron/crontabs/*; do [ -f "$f" ] && c=$((c+$(grep -cvE '^\s*(#|$)' "$f"))); done; echo "cron_usuarios_linhas=$c"
awk -F: '$3>=1000 && $3<60000{n++} END{print "usuarios_humanos=" n+0}' /etc/passwd
echo "selinux=$(getenforce || echo ausente)"
if command -v firewall-cmd >/dev/null && systemctl is-active -q firewalld; then echo firewalld_ativo=1; else echo firewalld_ativo=0; fi
if command -v ufw >/dev/null; then ufw status | head -1 | grep -qi active && echo ufw_ativo=1 || echo ufw_ativo=0; fi
echo "saida_pgdg_http=$(curl -s -o /dev/null -m 15 -w '%{http_code}' https://download.postgresql.org/pub/repos/yum/)"
if [ -n "${M2:-}" ]; then
  if timeout 6 bash -c "exec 3<>/dev/tcp/$M2/5432" 2>/dev/null; then echo micro2_5432_ip_privado=1; else echo micro2_5432_ip_privado=0; fi
fi
echo DIAG_END
'''

SAFE = re.compile(r"DIAG_(BEGIN|END)|[a-z0-9_]{1,60}=[A-Za-z0-9_.:+~/-]{0,120}")


def require(ok, message):
    if not ok:
        raise RuntimeError(message)


def all_rows(method, *args, **kwargs):
    return oci.pagination.list_call_get_all_results(method, *args, **kwargs).data


def allows_tcp(rule, port):
    if rule.source_type != "CIDR_BLOCK" or rule.protocol not in ("6", "all"):
        return False
    if rule.protocol == "all" or not rule.tcp_options or not rule.tcp_options.destination_port_range:
        return True
    p = rule.tcp_options.destination_port_range
    return p.min <= port <= p.max


def vm_por_nome(compute, compartment, name):
    vms = [i for i in all_rows(compute.list_instances, compartment)
           if i.display_name == name and i.lifecycle_state != "TERMINATED"]
    require(len(vms) == 1, "Identidade de " + name + " nao confirmada.")
    return vms[0]


def vnic_primaria(compute, network, compartment, vm):
    vnics = [network.get_vnic(a.vnic_id).data
             for a in all_rows(compute.list_vnic_attachments, compartment, instance_id=vm.id)
             if a.lifecycle_state == "ATTACHED" and a.vnic_id]
    primary = [v for v in vnics if v.is_primary]
    require(len(primary) == 1, "VNIC primaria nao confirmada.")
    return primary[0]


def ler_oci(cfg, compartment):
    opts = dict(timeout=(10, 35), retry_strategy=NR)
    compute = oci.core.ComputeClient(cfg, **opts)
    network = oci.core.VirtualNetworkClient(cfg, **opts)
    storage = oci.core.BlockstorageClient(cfg, **opts)
    vm = vm_por_nome(compute, compartment, NAME)
    require(vm.shape == "VM.Standard.E2.1.Micro", "Shape inesperado na micro-1.")
    print("micro1_estado=" + vm.lifecycle_state, flush=True)
    require(vm.lifecycle_state == "RUNNING", "micro-1 fora de RUNNING; nada a verificar.")
    print("micro1_criada=" + vm.time_created.strftime("%Y-%m-%d"))
    # Chaves dos metadados (as do lançamento; o authorized_keys atual pode ter outras).
    chaves = [l.split() for l in ((vm.metadata or {}).get("ssh_authorized_keys") or "").splitlines() if l.strip()]
    nossa = (ROOT / "diztudo-bd.pub").read_text().split()[:2]
    print("metadados_chaves=" + str(len(chaves)))
    for c in chaves:
        if c:
            print("metadados_chave_tipo=" + re.sub(r"[^A-Za-z0-9_.-]", "_", c[0])[:40])
    print("metadados_chave_nossa=" + str(int(any(c[:2] == nossa for c in chaves))))
    print("metadados_user_data=" + str(int(bool((vm.metadata or {}).get("user_data")))))
    # Imagem de origem.
    try:
        img = compute.get_image(vm.source_details.image_id).data
        print("imagem_os=" + re.sub(r"[^A-Za-z0-9_.-]", "_", img.operating_system or "")[:40])
        print("imagem_versao=" + re.sub(r"[^A-Za-z0-9_.-]", "_", img.operating_system_version or "")[:40])
    except Exception as exc:
        print("imagem_leitura=" + str(getattr(exc, "status", type(exc).__name__)))
        img = None
    # Agente e plugins.
    ac = vm.agent_config
    if ac:
        print("agente_todos_plugins_desligados=" + str(int(bool(ac.are_all_plugins_disabled))))
        print("agente_gerenciamento_desligado=" + str(int(bool(ac.is_management_disabled))))
        for p in ac.plugins_config or []:
            k = re.sub(r"[^a-z0-9]+", "_", p.name.lower()).strip("_")
            print("plugin_desejado_" + k + "=" + p.desired_state)
    try:
        pc = oci.compute_instance_agent.PluginClient(cfg, **opts)
        for p in pc.list_instance_agent_plugins(compartment, vm.id, retry_strategy=NR).data or []:
            k = re.sub(r"[^a-z0-9]+", "_", p.name.lower()).strip("_")
            print("plugin_estado_" + k + "=" + p.status)
    except Exception as exc:
        print("plugins_leitura=" + str(getattr(exc, "status", type(exc).__name__)))
    # Volume de inicialização.
    for a in all_rows(compute.list_boot_volume_attachments, vm.availability_domain, compartment, instance_id=vm.id):
        if a.lifecycle_state == "ATTACHED":
            bv = storage.get_boot_volume(a.boot_volume_id).data
            print("volume_boot_gb=" + str(bv.size_in_gbs))
    # Rede: IP público, mesma VCN da micro-2, regras de entrada para 22.
    vnic = vnic_primaria(compute, network, compartment, vm)
    require(bool(vnic.public_ip), "micro-1 sem IP publico; SSH externo impossivel.")
    ip = ipaddress.IPv4Address(vnic.public_ip)
    require(ip.is_global, "Endereco publico inesperado.")
    subnet = network.get_subnet(vnic.subnet_id).data
    regras = [r for sid in subnet.security_list_ids
              for r in (network.get_security_list(sid).data.ingress_security_rules or []) if allows_tcp(r, 22)]
    print("security_list_tcp22_regras=" + str(len(regras)))
    print("security_list_tcp22_publica=" + str(int(any(r.source == "0.0.0.0/0" for r in regras))))
    print("vnic_nsgs=" + str(len(vnic.nsg_ids or [])))
    m2 = vm_por_nome(compute, compartment, OUTRA)
    v2 = vnic_primaria(compute, network, compartment, m2)
    s2 = network.get_subnet(v2.subnet_id).data
    mesma = s2.vcn_id == subnet.vcn_id
    print("mesma_vcn_da_micro2=" + str(int(mesma)))
    print("mesma_subnet_da_micro2=" + str(int(s2.id == subnet.id)))
    usuarios = ["opc", "ubuntu"]
    if img and "ubuntu" in (img.operating_system or "").lower():
        usuarios = ["ubuntu", "opc"]
    return str(ip), (v2.private_ip if mesma else None), usuarios


def host_keys(ip, known):
    for tentativa in range(1, 4):
        scan = subprocess.run(["ssh-keyscan", "-T", "15", "-t", "ed25519,ecdsa,rsa", ip],
                              capture_output=True, text=True, timeout=60)
        linhas = [l for l in scan.stdout.splitlines() if len(l.split()) == 3 and l.split()[0] == ip]
        if linhas:
            known.write_text("\n".join(linhas) + "\n")
            fp = subprocess.run(["ssh-keygen", "-lf", str(known)], capture_output=True, text=True, timeout=10)
            for l in fp.stdout.splitlines():
                parts = l.split()
                if len(parts) >= 2 and re.fullmatch(r"SHA256:[A-Za-z0-9+/]{43}", parts[1]):
                    tipo = re.sub(r"[^A-Za-z0-9]", "", parts[-1]).lower()
                    print("host_key_" + tipo + "=" + parts[1], flush=True)
            return True
        print("keyscan_tentativa_" + str(tentativa) + "=vazia", flush=True)
    return False


def main():
    cfg = oci.config.from_file()
    require(cfg["region"] == "sa-saopaulo-1" == os.environ["REGIAO"], "Regiao inesperada.")
    ip, m2_privado, usuarios = ler_oci(cfg, os.environ["TENANCY"])
    try:
        with socket.create_connection((ip, 22), timeout=10) as conn:
            conn.settimeout(10)
            banner = conn.recv(256).decode("ascii", "replace").strip()
        m = re.match(r"SSH-2\.0-([A-Za-z]+)_?([0-9][0-9A-Za-z.]*)?", banner)
        print("tcp22=1")
        print("ssh_servidor=" + (m.group(1) + "_" + (m.group(2) or "") if m else "outro"))
    except OSError as exc:
        print("tcp22=0")
        print("ACESSO_MICRO1=porta_22_fechada")
        return
    key = os.environ["ORACLE_SSH_KEY_FILE"]
    derived = subprocess.run(["ssh-keygen", "-y", "-P", "", "-f", key], capture_output=True, text=True, timeout=10)
    require(derived.returncode == 0 and derived.stdout.split()[:2] == (ROOT / "diztudo-bd.pub").read_text().split()[:2],
            "Chave SSH do segredo diverge da publica versionada.")
    with tempfile.TemporaryDirectory() as tmp:
        known = Path(tmp) / "known_hosts"
        require(host_keys(ip, known), "Sem chave de host; nenhum login tentado.")
        base = ["ssh", "-F", "/dev/null", "-i", key, "-o", "IdentitiesOnly=yes", "-o", "BatchMode=yes",
                "-o", "PreferredAuthentications=publickey", "-o", "StrictHostKeyChecking=yes",
                "-o", "UserKnownHostsFile=" + str(known), "-o", "GlobalKnownHostsFile=/dev/null",
                "-o", "ConnectTimeout=15", "-o", "ConnectionAttempts=1", "-o", "ForwardAgent=no",
                "-o", "ClearAllForwardings=yes", "-o", "ServerAliveInterval=15", "-o", "ServerAliveCountMax=8",
                "-o", "LogLevel=ERROR", "-T"]
        for usuario in usuarios:
            r = subprocess.run(base + [usuario + "@" + ip, "true"], capture_output=True, text=True, timeout=60)
            print("login_" + usuario + "=" + ("1" if r.returncode == 0 else "0"), flush=True)
            if r.returncode != 0:
                continue
            s = subprocess.run(base + [usuario + "@" + ip, "sudo -n true"], capture_output=True, text=True, timeout=60)
            sudo = s.returncode == 0
            print("sudo_sem_senha=" + str(int(sudo)), flush=True)
            entrada = ("M2=" + m2_privado + "\n" if m2_privado else "") + REMOTE
            cmd = base + [usuario + "@" + ip, "sudo -n bash -s" if sudo else "bash -s"]
            r = subprocess.run(cmd, input=entrada, capture_output=True, text=True, timeout=900)
            linhas = r.stdout.splitlines()
            for l in linhas:
                if SAFE.fullmatch(l):
                    print(l, flush=True)
            require("DIAG_END" in linhas, "Inventario incompleto; codigo SSH=" + str(r.returncode))
            print("ACESSO_MICRO1=ok_" + usuario + ("_sudo" if sudo else "_sem_sudo"))
            return
        print("ACESSO_MICRO1=chave_recusada")


if __name__ == "__main__":
    try:
        main()
    except RuntimeError as exc:
        print("::error::" + str(exc)); sys.exit(1)
    except Exception as exc:
        print("::error::Verificacao interrompida: " + type(exc).__name__); sys.exit(1)
