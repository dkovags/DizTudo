"""PD0031: etapa 3, preparo da micro-1 (aprovada pelo Diego no chat em 12/12/2026: "Sim, pode rodar").

1. OCI: confere a micro-1 recriada (criada em 12/12/2026) e a micro-2, lê os IPs privados (mesma sub-rede)
   e cria o NSG diztudo-pg-micro1 só na VNIC da micro-2, com uma regra TCP 5432 a partir do IP privado da
   micro-1 /32. O NSG do cPanel e a lista de segurança da sub-rede não mudam.
2. micro-2 (etapa3_micro2.sh): firewalld e linha hostssl/SCRAM no pg_hba para esse IP; reload sem reinício.
3. micro-1 (etapa3_micro1.sh, unidade systemd separada): swap extra, kdump desligado e reserva tirada do
   boot, PHP CLI e extensões, pdftotext, git, cliente PostgreSQL 17, usuário diztudo sem login, teste TLS
   até a micro-2 sem senha.
4. Um reinício normal da micro-1 (não forçado), para a memória da reserva voltar, e conferência depois dele.
5. Teste negativo do runner: a 5432 pública da micro-2 continua fechada.
Não imprime IPs, não leva senha para a micro-1, não carrega dados e não mexe no Neon nem no cPanel.
"""
import ipaddress
import os
import re
import socket
import sys
import time
from pathlib import Path

import oci
from diagnostico_recuperacao_pg17 import require, all_rows
from ssh_vm import OPTS, executar, vm_e_vnic

M1, M2 = "diztudo-micro-1", "diztudo-micro-2"
FP_M1 = "SHA256:Zs/wcM5Ce/KlG4VR7IO/4MkWcqpYB5t+L5azlka5rk4"
FP_M2 = "SHA256:jQJUpNwxCy0HiZ5Robf8u9z1fkZCcpFrCqYlmX1E9bM"
NSG_NAME = "diztudo-pg-micro1"
AQUI = Path(__file__).parent
SAFE = re.compile(r"DIAG_(BEGIN|END)|[A-Za-z0-9_]+=[A-Za-z0-9_.:+~,-]{0,80}")


def regra_m1(r, ip):
    t = r.tcp_options
    return (r.direction == "INGRESS" and r.protocol == "6" and r.source == ip + "/32"
            and r.source_type == "CIDR_BLOCK" and not r.is_stateless and t is not None
            and t.destination_port_range is not None and t.destination_port_range.min == 5432
            and t.destination_port_range.max == 5432 and t.source_port_range is None)


def nsg_micro1(cfg, compartment, vnic2, ip1):
    net = oci.core.VirtualNetworkClient(cfg, **OPTS)
    vcn = net.get_subnet(vnic2.subnet_id).data.vcn_id
    nsgs = [n for n in all_rows(net.list_network_security_groups, compartment_id=compartment, vcn_id=vcn)
            if n.display_name == NSG_NAME and n.lifecycle_state != "TERMINATED"]
    require(len(nsgs) <= 1, "Mais de um NSG com o mesmo nome.")
    if nsgs:
        nsg = nsgs[0]
        print("nsg_existente=1", flush=True)
    else:
        nsg = net.create_network_security_group(oci.core.models.CreateNetworkSecurityGroupDetails(
            compartment_id=compartment, vcn_id=vcn, display_name=NSG_NAME,
            freeform_tags={"projeto": "diztudo", "item": "PD0031"})).data
        nsg = oci.wait_until(net, net.get_network_security_group(nsg.id), "lifecycle_state", "AVAILABLE",
                             max_wait_seconds=180).data
        print("nsg_criado=1", flush=True)
    rules = all_rows(net.list_network_security_group_security_rules, nsg.id)
    extras = [r.id for r in rules if not regra_m1(r, ip1)]
    if extras:
        net.remove_network_security_group_security_rules(nsg.id,
            oci.core.models.RemoveNetworkSecurityGroupSecurityRulesDetails(security_rule_ids=extras))
    if not any(regra_m1(r, ip1) for r in rules):
        net.add_network_security_group_security_rules(nsg.id,
            oci.core.models.AddNetworkSecurityGroupSecurityRulesDetails(security_rules=[
                oci.core.models.AddSecurityRuleDetails(
                    direction="INGRESS", protocol="6", source=ip1 + "/32", source_type="CIDR_BLOCK",
                    is_stateless=False, description="PostgreSQL so da micro-1 (PD0031)",
                    tcp_options=oci.core.models.TcpOptions(
                        destination_port_range=oci.core.models.PortRange(min=5432, max=5432)))]))
    rules = all_rows(net.list_network_security_group_security_rules, nsg.id)
    require(len(rules) == 1 and regra_m1(rules[0], ip1), "Regras do NSG divergentes.")
    print("nsg_regras=1", flush=True)
    vnic = net.get_vnic(vnic2.id).data
    atuais = list(vnic.nsg_ids or [])
    if nsg.id not in atuais:
        require(len(atuais) <= 4, "VNIC da micro-2 sem espaco para outro NSG.")
        net.update_vnic(vnic.id, oci.core.models.UpdateVnicDetails(nsg_ids=atuais + [nsg.id]))
    vnic = net.get_vnic(vnic2.id).data
    require(nsg.id in (vnic.nsg_ids or []), "NSG nao associado a VNIC da micro-2.")
    require(len(vnic.nsg_ids) == len(atuais) + (0 if nsg.id in atuais else 1), "NSG anterior da micro-2 alterado.")
    print("nsg_na_vnic_micro2=1", flush=True)
    print("vnic_micro2_nsgs=" + str(len(vnic.nsg_ids)), flush=True)


def valores(lines):
    return dict(l.split("=", 1) for l in lines if "=" in l and SAFE.fullmatch(l))


def rodar_micro1(ip1, ip2_priv):
    script = (AQUI / "etapa3_micro1.sh").read_text()
    inicio = ("set -euo pipefail\necho DIAG_BEGIN\n"
              "if systemctl is-active --quiet diztudo-etapa3; then echo ja_em_execucao=1; exit 4; fi\n"
              "install -d -m 700 /root/diztudo-etapa3\n"
              "cat > /root/diztudo-etapa3/etapa3.sh <<'DIZTUDO_ETAPA3_FIM'\n" + script + "\nDIZTUDO_ETAPA3_FIM\n"
              "chmod 700 /root/diztudo-etapa3/etapa3.sh\n"
              "systemctl reset-failed diztudo-etapa3 >/dev/null 2>&1 || true\n"
              "systemd-run --unit=diztudo-etapa3 --collect --setenv=M2=" + ip2_priv +
              " /bin/bash /root/diztudo-etapa3/etapa3.sh >/dev/null 2>&1\n"
              "echo etapa3_iniciada=1\necho DIAG_END\n")
    lines = executar(ip1, FP_M1, inicio, SAFE, timeout=180)
    require("etapa3_iniciada=1" in lines, "Etapa 3 nao iniciada na micro-1.")
    ler = ("set -u\necho DIAG_BEGIN\ncat /var/lib/diztudo-etapa3/status 2>/dev/null\n"
           "awk '/^MemAvailable:/{printf \"ram_disponivel_mib=%d\\n\",$2/1024} /^SwapFree:/{printf \"swap_livre_mib=%d\\n\",$2/1024}' /proc/meminfo\n"
           "echo DIAG_END\n")
    prazo = time.monotonic() + 50 * 60
    vistos = 0
    while time.monotonic() < prazo:
        time.sleep(30)
        try:
            lines = executar(ip1, FP_M1, ler, re.compile(r"(?!)"), timeout=90)
        except (RuntimeError, OSError, Exception) as exc:  # SSH pode falhar com pouca memória; tenta de novo
            print("leitura_pendente=" + type(exc).__name__, flush=True)
            continue
        status = [l for l in lines if l != "DIAG_BEGIN" and l != "DIAG_END" and not l.startswith(("ram_disponivel", "swap_livre"))]
        for l in status[vistos:]:
            if SAFE.fullmatch(l):
                print(l, flush=True)
        vistos = max(vistos, len(status))
        mem = [l for l in lines if l.startswith(("ram_disponivel", "swap_livre"))]
        if mem and all(SAFE.fullmatch(m) for m in mem):
            print("memoria " + " ".join(mem), flush=True)
        fim = [l for l in status if l.startswith("ETAPA3_FIM=")]
        if fim:
            return valores(status), fim[-1].split("=", 1)[1]
    raise RuntimeError("Etapa 3 sem conclusao em 50 min; nada repetido automaticamente.")


CONFERIR = r'''set -u
export LC_ALL=C
echo DIAG_BEGIN
awk '{printf "uptime_seconds=%d\n",$1}' /proc/uptime
awk '/^MemTotal:/{printf "mem_total_mib=%d\n",$2/1024} /^MemAvailable:/{printf "ram_disponivel_mib=%d\n",$2/1024} /^SwapTotal:/{printf "swap_total_mib=%d\n",$2/1024}' /proc/meminfo
if grep -q 'crashkernel=' /proc/cmdline; then echo cmdline_crashkernel=1; else echo cmdline_crashkernel=0; fi
echo "crash_size_mib=$(( $(cat /sys/kernel/kexec_crash_size 2>/dev/null || echo 0) / 1048576 ))"
if systemctl is-enabled --quiet kdump.service 2>/dev/null; then echo kdump_enabled=1; else echo kdump_enabled=0; fi
echo "php_versao=$(php -r 'echo PHP_VERSION;' 2>/dev/null | tr -c '0-9.\n' '_')"
if php -m 2>/dev/null | grep -qx pdo_pgsql; then echo php_pdo_pgsql=1; else echo php_pdo_pgsql=0; fi
if command -v pdftotext >/dev/null; then echo pdftotext=1; else echo pdftotext=0; fi
if command -v git >/dev/null; then echo git=1; else echo git=0; fi
tls=$(timeout 20 openssl s_client -starttls postgres -connect "$M2:5432" -brief </dev/null 2>&1 | awk -F': ' '/^Protocol version/{print $2}' | tr -c 'A-Za-z0-9.\n' '_')
echo "micro2_tls=${tls:-nenhum}"
echo "selinux=$(getenforce)"
if systemctl is-active --quiet firewalld; then echo firewalld_ativo=1; else echo firewalld_ativo=0; fi
echo "portas_tcp=$(ss -H -ltn | awk '{n=split($4,a,":"); print a[n]}' | sort -un | paste -sd_)"
journalctl -k -b --no-pager -q 2>/dev/null | awk 'tolower($0) ~ /out of memory|oom-kill|killed process/{n++} END{print "kernel_oom=" n+0}'
echo DIAG_END
'''


def reiniciar_e_conferir(ip1, ip2_priv):
    lines = executar(ip1, FP_M1, "set -eu\necho DIAG_BEGIN\nsystemd-run --unit=diztudo-reboot-etapa3 --on-active=10 "
                     "/usr/bin/systemctl reboot >/dev/null 2>&1\necho reinicio_agendado=1\necho DIAG_END\n", SAFE, timeout=90)
    require("reinicio_agendado=1" in lines, "Reinicio nao agendado.")
    pedido = time.monotonic()
    print("FASE=aguardando_reinicio", flush=True)
    time.sleep(75)
    while time.monotonic() < pedido + 15 * 60:
        try:
            lines = executar(ip1, FP_M1, "M2=" + ip2_priv + "\n" + CONFERIR, SAFE, timeout=120)
        except Exception as exc:
            print("conferencia_pendente=" + type(exc).__name__, flush=True)
            time.sleep(30)
            continue
        v = valores(lines)
        if int(v.get("uptime_seconds", "999999")) > time.monotonic() - pedido + 10:
            print("reinicio_ainda_nao_ocorreu=1", flush=True)
            time.sleep(20)
            continue
        return v
    raise RuntimeError("Prazo encerrado sem confirmar o reinicio; nao repetir automaticamente.")


def main():
    cfg = oci.config.from_file()
    require(cfg["region"] == "sa-saopaulo-1", "Regiao inesperada.")
    compartment = os.environ["TENANCY"]
    print("FASE=oci", flush=True)
    vm1, vnic1 = vm_e_vnic(cfg, compartment, M1)
    require(vm1.time_created.date().isoformat() == "2026-12-12", "micro-1 nao e a recriada em 12/12.")
    vm2, vnic2 = vm_e_vnic(cfg, compartment, M2)
    require(vnic1.subnet_id == vnic2.subnet_id, "micro-1 e micro-2 em sub-redes diferentes.")
    ip1_priv, ip2_priv = vnic1.private_ip, vnic2.private_ip
    require(ipaddress.IPv4Address(ip1_priv) in ipaddress.IPv4Network("10.0.0.0/24")
            and ipaddress.IPv4Address(ip2_priv) in ipaddress.IPv4Network("10.0.0.0/24"), "IPs fora da sub-rede.")
    print("mesma_subnet=1", flush=True)
    nsg_micro1(cfg, compartment, vnic2, ip1_priv)

    print("FASE=micro2", flush=True)
    lines = executar(vnic2.public_ip, FP_M2, "M1=" + ip1_priv + "\n" + (AQUI / "etapa3_micro2.sh").read_text(),
                     SAFE, timeout=300)
    v2 = valores(lines)
    esperado2 = {"firewall_regra_micro1": "1", "firewall_5432_aberta_geral": "0", "hba_linha_micro1": "1",
                 "hba_erros": "0", "hba_hostssl_micro1": "1", "hba_regras_aceitam": "2", "hba_recusa_final": "2",
                 "service_active": "1", "selinux": "Enforcing", "ETAPA3_MICRO2_OK": "1"}
    falhas = [k for k, val in esperado2.items() if v2.get(k) != val]
    require(not falhas, "micro-2 com pendencias: " + ",".join(falhas))

    print("FASE=micro1", flush=True)
    v1, rc = rodar_micro1(vnic1.public_ip, ip2_priv)
    require(rc == "0", "Etapa 3 na micro-1 terminou com erro na fase " + v1.get("erro_fase", "desconhecida") + ".")
    esperado1 = {"grubby_crashkernel_restantes": "0", "kdump_enabled": "0", "php_faltando": "",
                 "micro2_tcp": "1", "micro2_tls": "TLSv1.3", "micro2_hba": "senha_exigida",
                 "micro2_sem_tls": "recusada", "usuario_sem_login": "1", "usuario_sudo": "0", "usuario_dir": "750:diztudo",
                 "selinux": "Enforcing", "firewalld_ativo": "1", "kernel_oom_rodada": "0", "ETAPA3_REMOTO_OK": "1"}
    falhas = [k for k, val in esperado1.items() if v1.get(k) != val]
    for k in ("pdftotext_versao", "git_versao", "psql_versao", "php_versao"):
        if not re.fullmatch(r"[0-9]+(\.[0-9]+)+", v1.get(k, "")):
            falhas.append(k)
    require(not falhas, "micro-1 com pendencias antes do reinicio: " + ",".join(falhas))

    print("FASE=reinicio_micro1", flush=True)
    v3 = reiniciar_e_conferir(vnic1.public_ip, ip2_priv)
    esperado3 = {"cmdline_crashkernel": "0", "crash_size_mib": "0", "kdump_enabled": "0", "php_pdo_pgsql": "1",
                 "pdftotext": "1", "git": "1", "micro2_tls": "TLSv1.3", "selinux": "Enforcing",
                 "firewalld_ativo": "1", "kernel_oom": "0"}
    falhas = [k for k, val in esperado3.items() if v3.get(k) != val]
    if int(v3.get("swap_total_mib", "0")) < 2900:
        falhas.append("swap_total")
    require(not falhas, "Reinicio feito, mas com pendencias: " + ",".join(falhas))

    print("FASE=teste_externo", flush=True)
    s = socket.socket(); s.settimeout(8)
    try:
        s.connect((vnic2.public_ip, 5432)); externo = "aberta"
    except OSError:
        externo = "bloqueada"
    finally:
        s.close()
    print("porta_5432_publica_micro2=" + externo, flush=True)
    require(externo == "bloqueada", "A 5432 publica da micro-2 respondeu ao runner.")
    print("ETAPA3_MICRO1_OK=1", flush=True)


if __name__ == "__main__":
    try:
        main()
    except RuntimeError as exc:
        print("::error::" + str(exc)); sys.exit(1)
    except oci.exceptions.ServiceError as exc:
        print("::error::OCI status=" + str(exc.status) + " code=" + str(exc.code)); sys.exit(1)
    except Exception as exc:
        print("::error::Etapa 3 interrompida: " + type(exc).__name__); sys.exit(1)
