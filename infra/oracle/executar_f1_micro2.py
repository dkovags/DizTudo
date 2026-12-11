"""PD0031: F1 na micro-2 (aprovada pelo Diego no chat em 11/12/2026: "F1 e tirar o kdump").

Na OCI: grupo de segurança de rede diztudo-pg-cpanel só na VNIC da micro-2, com uma regra de entrada
TCP 5432 a partir do IP de saída do cPanel /32 (a lista de segurança da sub-rede não muda); bucket
privado diztudo-backup-pg no Object Storage Always Free e um endereço pré-autenticado de leitura e
escrita sem listagem, entregue à VM pelo stdin do SSH e nunca impresso. Na VM: infra/oracle/f1_micro2.sh.
Depois, teste negativo do runner para a porta 5432 (origem fora da lista tem de ser bloqueada).
Não cria nem remove VMs, não muda a micro-1, Neon, cPanel nem carrega dados.
"""
import datetime
import ipaddress
import os
from pathlib import Path
import re
import socket
import sys

import oci
from diagnostico_recuperacao_pg17 import require, all_rows, NAME
from diagnostico_pacotes_pg17 import executar

CPANEL_IP = os.environ["CPANEL_IP"]
NSG_NAME = "diztudo-pg-cpanel"
BUCKET = "diztudo-backup-pg"
PAR_NAME = "diztudo-backup-micro2"
PAR_EXPIRA = datetime.datetime(2028, 12, 11, tzinfo=datetime.timezone.utc)
SAFE = re.compile(r"DIAG_(BEGIN|END)|PHASE=[a-z_]+|[a-z0-9_]+=[A-Za-z0-9_.:+~-]{0,80}")
OPTS = dict(timeout=(10, 60), retry_strategy=oci.retry.NoneRetryStrategy())

def regra_cpanel(r):
    t = r.tcp_options
    return (r.direction == "INGRESS" and r.protocol == "6" and r.source == CPANEL_IP + "/32"
            and r.source_type == "CIDR_BLOCK" and not r.is_stateless and t is not None
            and t.destination_port_range is not None and t.destination_port_range.min == 5432
            and t.destination_port_range.max == 5432 and t.source_port_range is None)

def abre_5432_geral(rules):
    for r in rules or []:
        if getattr(r, "source", None) not in ("0.0.0.0/0", "::/0"):
            continue
        if r.protocol == "all":
            return True
        if r.protocol == "6":
            t = r.tcp_options
            pr = t.destination_port_range if t else None
            if pr is None or pr.min <= 5432 <= pr.max:
                return True
    return False

def rede(cfg, compartment):
    compute = oci.core.ComputeClient(cfg, **OPTS)
    net = oci.core.VirtualNetworkClient(cfg, **OPTS)
    vms = [i for i in all_rows(compute.list_instances, compartment)
           if i.display_name == NAME and i.lifecycle_state != "TERMINATED"]
    require(len(vms) == 1 and vms[0].lifecycle_state == "RUNNING", "Identidade da micro-2 nao confirmada.")
    vnics = [net.get_vnic(a.vnic_id).data
             for a in all_rows(compute.list_vnic_attachments, compartment, instance_id=vms[0].id)
             if a.lifecycle_state == "ATTACHED" and a.vnic_id]
    primary = [v for v in vnics if v.is_primary]
    require(len(primary) == 1, "VNIC primaria nao confirmada.")
    vnic = primary[0]
    private_ip = str(ipaddress.IPv4Address(vnic.private_ip))
    public_ip = str(ipaddress.IPv4Address(vnic.public_ip))
    subnet = net.get_subnet(vnic.subnet_id).data
    geral = any(abre_5432_geral(net.get_security_list(s).data.ingress_security_rules)
                for s in subnet.security_list_ids or [])
    print("security_list_5432_aberta_geral=" + str(int(geral)), flush=True)
    require(not geral, "Lista de seguranca ja abre 5432 para qualquer origem; parar e revisar.")
    nsgs = [n for n in all_rows(net.list_network_security_groups, compartment_id=compartment, vcn_id=subnet.vcn_id)
            if n.display_name == NSG_NAME and n.lifecycle_state != "TERMINATED"]
    require(len(nsgs) <= 1, "Mais de um NSG com o mesmo nome.")
    if nsgs:
        nsg = nsgs[0]
        print("nsg_existente=1", flush=True)
    else:
        nsg = net.create_network_security_group(oci.core.models.CreateNetworkSecurityGroupDetails(
            compartment_id=compartment, vcn_id=subnet.vcn_id, display_name=NSG_NAME,
            freeform_tags={"projeto": "diztudo", "item": "PD0031"})).data
        nsg = oci.wait_until(net, net.get_network_security_group(nsg.id), "lifecycle_state", "AVAILABLE",
                             max_wait_seconds=180).data
        print("nsg_criado=1", flush=True)
    rules = all_rows(net.list_network_security_group_security_rules, nsg.id)
    extras = [r.id for r in rules if not regra_cpanel(r)]
    if extras:
        net.remove_network_security_group_security_rules(nsg.id,
            oci.core.models.RemoveNetworkSecurityGroupSecurityRulesDetails(security_rule_ids=extras))
    if not any(regra_cpanel(r) for r in rules):
        net.add_network_security_group_security_rules(nsg.id,
            oci.core.models.AddNetworkSecurityGroupSecurityRulesDetails(security_rules=[
                oci.core.models.AddSecurityRuleDetails(
                    direction="INGRESS", protocol="6", source=CPANEL_IP + "/32", source_type="CIDR_BLOCK",
                    is_stateless=False, description="PostgreSQL so do cPanel (PD0031)",
                    tcp_options=oci.core.models.TcpOptions(
                        destination_port_range=oci.core.models.PortRange(min=5432, max=5432)))]))
    rules = all_rows(net.list_network_security_group_security_rules, nsg.id)
    require(len(rules) == 1 and regra_cpanel(rules[0]), "Regras do NSG divergentes.")
    print("nsg_regras=1", flush=True)
    atuais = list(vnic.nsg_ids or [])
    if nsg.id not in atuais:
        net.update_vnic(vnic.id, oci.core.models.UpdateVnicDetails(nsg_ids=atuais + [nsg.id]))
    vnic = net.get_vnic(vnic.id).data
    require(nsg.id in (vnic.nsg_ids or []), "NSG nao associado a VNIC da micro-2.")
    print("nsg_na_vnic_micro2=1", flush=True)
    print("vnic_nsgs=" + str(len(vnic.nsg_ids or [])), flush=True)
    return private_ip, public_ip

def bucket(cfg, compartment):
    os_client = oci.object_storage.ObjectStorageClient(cfg, **OPTS)
    ns = os_client.get_namespace().data
    try:
        b = os_client.get_bucket(ns, BUCKET).data
        print("bucket_existente=1", flush=True)
    except oci.exceptions.ServiceError as exc:
        require(exc.status == 404, "Leitura do bucket falhou: " + str(exc.status))
        b = os_client.create_bucket(ns, oci.object_storage.models.CreateBucketDetails(
            name=BUCKET, compartment_id=compartment, public_access_type="NoPublicAccess",
            storage_tier="Standard", versioning="Disabled", object_events_enabled=False,
            freeform_tags={"projeto": "diztudo", "item": "PD0031"})).data
        print("bucket_criado=1", flush=True)
    require(b.public_access_type == "NoPublicAccess" and b.storage_tier == "Standard", "Bucket fora do esperado.")
    print("bucket_privado=1", flush=True)
    return os_client, ns

PAR_RE = re.compile(r"https://(objectstorage\.sa-saopaulo-1\.oraclecloud\.com|[a-z0-9]+\.objectstorage\.sa-saopaulo-1\.oci\.customer-oci\.com)/p/\S+/o/")

def criar_par(os_client, ns):
    # PAR com este nome sem cópia na VM não tem uso (o endereço só aparece na criação): revoga antes.
    antigos = [p.id for p in all_rows(os_client.list_preauthenticated_requests, ns, BUCKET) if p.name == PAR_NAME]
    for pid in antigos:
        os_client.delete_preauthenticated_request(ns, BUCKET, pid)
    print("par_orfaos_revogados=" + str(len(antigos)), flush=True)
    par = os_client.create_preauthenticated_request(ns, BUCKET,
        oci.object_storage.models.CreatePreauthenticatedRequestDetails(
            name=PAR_NAME, access_type="AnyObjectReadWrite", bucket_listing_action="Deny",
            time_expires=PAR_EXPIRA)).data
    url = getattr(par, "full_path", None) or ("https://objectstorage.sa-saopaulo-1.oraclecloud.com" + par.access_uri)
    require(PAR_RE.fullmatch(url), "Formato do PAR inesperado.")
    print("par_criado=1", flush=True)
    print("par_expira=" + PAR_EXPIRA.date().isoformat(), flush=True)
    return url

def main():
    require(ipaddress.IPv4Address(CPANEL_IP).is_global, "IP do cPanel invalido.")
    cfg = oci.config.from_file()
    require(cfg["region"] == "sa-saopaulo-1", "Regiao inesperada.")
    compartment = os.environ["TENANCY"]
    print("FASE=oci_rede", flush=True)
    private_ip, public_ip = rede(cfg, compartment)
    print("FASE=oci_bucket", flush=True)
    os_client, ns = bucket(cfg, compartment)
    print("FASE=vm_checagem", flush=True)
    lines, _ = executar("set -u\necho DIAG_BEGIN\nif test -s /etc/diztudo/backup-par; then echo par_na_vm=1; else echo par_na_vm=0; fi\necho DIAG_END\n",
                        SAFE, timeout=120)
    url = "" if "par_na_vm=1" in lines else criar_par(os_client, ns)
    script = (Path(__file__).parent / "f1_micro2.sh").read_text()
    header = "CPANEL_IP=%s\nPRIVATE_IP=%s\nPAR_URL='%s'\n" % (CPANEL_IP, private_ip, url)
    print("FASE=vm_f1", flush=True)
    lines, _ = executar(header + script, SAFE, timeout=2400)
    v = dict(l.split("=", 1) for l in lines if "=" in l)
    print("FASE=teste_externo", flush=True)
    s = socket.socket(); s.settimeout(8)
    try:
        s.connect((public_ip, 5432)); externo = "aberta"
    except OSError:
        externo = "bloqueada"
    finally:
        s.close()
    print("porta_5432_do_runner=" + externo, flush=True)
    checks = {"firewall_regra_cpanel": "1", "firewall_5432_aberta_geral": "0", "credenciais_guardadas": "8",
              "credenciais_modo": "600", "papeis_login": "8", "papeis_scram": "8", "bases_criadas": "7",
              "bases_locale_ok": "7", "pg_trgm_bases": "6", "bases_tabelas_usuario": "0", "service_active": "1",
              "param_ssl": "on", "param_password_encryption": "scram-sha-256", "param_effective_cache_size": "384MB",
              "listen_inclui_privado": "1", "hba_erros": "0", "hba_hostssl_cpanel": "1", "hba_aceita_outros": "0",
              "listeners_privado": "1", "tcp_origem_nao_cpanel_recusada": "1", "par_modo": "600",
              "timer_backup": "1", "timer_restauracao": "1", "backup_rc": "0", "backup_bases_ok": "7",
              "restauracao_rc": "0", "restauracao_bases_ok": "7", "selinux": "Enforcing", "F1_REMOTO_OK": "1"}
    failed = [k for k, val in checks.items() if v.get(k) != val]
    if externo != "bloqueada":
        failed.append("porta_5432_aberta_para_runner")
    if failed:
        raise RuntimeError("F1 com pendencias: " + ",".join(failed))
    print("F1_MICRO2_OK=1", flush=True)

if __name__ == "__main__":
    try:
        main()
    except RuntimeError as exc:
        print("::error::" + str(exc)); sys.exit(1)
    except oci.exceptions.ServiceError as exc:
        print("::error::OCI status=" + str(exc.status) + " code=" + str(exc.code)); sys.exit(1)
    except Exception as exc:
        print("::error::F1 interrompida: " + type(exc).__name__); sys.exit(1)
