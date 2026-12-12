"""PD0031, etapa 3: diagnóstico somente leitura de por que a micro-2 não responde na porta 22.

Não altera nada. Lê o estado da instância, as regras da security list e dos NSGs da VNIC
(resumidas, sem IPs), as métricas de CPU e memória das últimas horas e testa a porta 22 da
micro-2 e da micro-1 (controle). Imprime só contagens e estados.
"""
import datetime as dt
import os
import socket
import sys

import oci
from diagnostico_recuperacao_pg17 import require, all_rows
from ssh_vm import OPTS

AGORA = dt.datetime.now(dt.timezone.utc)


def porta(ip, p):
    try:
        with socket.create_connection((ip, p), timeout=10) as c:
            c.settimeout(20)
            try:
                b = c.recv(64)
            except OSError:
                return "tcp_ok_sem_banner"
            return "banner_ok" if b.startswith(b"SSH-") else "tcp_ok_outro"
    except ConnectionRefusedError:
        return "recusada"
    except OSError:
        return "sem_resposta"


def resumo_regra(r):
    if r.protocol == "all":
        portas = "todas"
    elif r.protocol == "6" and r.tcp_options and r.tcp_options.destination_port_range:
        pr = r.tcp_options.destination_port_range
        portas = str(pr.min) + "-" + str(pr.max)
    elif r.protocol == "6":
        portas = "tcp_todas"
    else:
        portas = "proto" + str(r.protocol)
    origem = "publica" if (r.source or "") == "0.0.0.0/0" else ("rede_interna" if (r.source or "").startswith("10.") else "restrita")
    return portas + ":" + origem


def main():
    cfg = oci.config.from_file()
    comp = os.environ["TENANCY"]
    compute = oci.core.ComputeClient(cfg, **OPTS)
    net = oci.core.VirtualNetworkClient(cfg, **OPTS)
    vms = {}
    for nome in ("diztudo-micro-2", "diztudo-micro-1"):
        lst = [i for i in all_rows(compute.list_instances, comp)
               if i.display_name == nome and i.lifecycle_state != "TERMINATED"]
        require(len(lst) == 1, "Identidade de " + nome + " nao confirmada.")
        vm = lst[0]
        rot = "m2" if nome.endswith("2") else "m1"
        print(rot + "_estado=" + vm.lifecycle_state, flush=True)
        att = [a for a in all_rows(compute.list_vnic_attachments, comp, instance_id=vm.id)
               if a.lifecycle_state == "ATTACHED"]
        vnic = [net.get_vnic(a.vnic_id).data for a in att]
        vnic = [v for v in vnic if v.is_primary][0]
        print(rot + "_ip_publico=" + ("1" if vnic.public_ip else "0"))
        print(rot + "_nsgs=" + str(len(vnic.nsg_ids or [])))
        for i, nid in enumerate(vnic.nsg_ids or []):
            nsg = net.get_network_security_group(nid).data
            regras = all_rows(net.list_network_security_group_security_rules, nid)
            print(rot + "_nsg" + str(i) + "_estado=" + nsg.lifecycle_state)
            print(rot + "_nsg" + str(i) + "_regras=" + ",".join(
                (x.direction[:2].lower() + ":" + resumo_regra(x)) for x in regras) or "nenhuma")
        sub = net.get_subnet(vnic.subnet_id).data
        print(rot + "_subnet_estado=" + sub.lifecycle_state)
        for sid in sub.security_list_ids:
            sl = net.get_security_list(sid).data
            print(rot + "_sl_entrada=" + ",".join(resumo_regra(x) for x in (sl.ingress_security_rules or [])))
            print(rot + "_sl_saida=" + str(len(sl.egress_security_rules or [])))
        vms[rot] = (vm, vnic)
    m2, v2 = vms["m2"]
    print("m2_porta22=" + porta(v2.public_ip, 22), flush=True)
    print("m1_porta22=" + porta(vms["m1"][1].public_ip, 22), flush=True)
    print("m2_porta5432_publica=" + porta(v2.public_ip, 5432), flush=True)
    # Ações recentes na instância (reinícios, paradas), sem detalhes.
    try:
        mon = oci.monitoring.MonitoringClient(cfg, **OPTS)
        for metrica in ("CpuUtilization", "MemoryUtilization"):
            q = metrica + '[5m]{resourceId = "' + m2.id + '"}.mean()'
            res = mon.summarize_metrics_data(comp, oci.monitoring.models.SummarizeMetricsDataDetails(
                namespace="oci_computeagent", query=q,
                start_time=AGORA - dt.timedelta(hours=8), end_time=AGORA)).data
            pts = [p for s in res for p in s.aggregated_datapoints]
            pts.sort(key=lambda p: p.timestamp)
            print("m2_" + metrica + "_pontos=" + str(len(pts)))
            if pts:
                ult = pts[-1]
                print("m2_" + metrica + "_ultimo_min_atras=" + str(int((AGORA - ult.timestamp).total_seconds() // 60)))
                print("m2_" + metrica + "_ultimo=" + str(round(ult.value, 1)))
                print("m2_" + metrica + "_max=" + str(round(max(p.value for p in pts), 1)))
                horas = {}
                for p in pts:
                    h = p.timestamp.strftime("%H")
                    horas[h] = max(horas.get(h, 0), p.value)
                print("m2_" + metrica + "_max_por_hora_utc=" + ",".join(h + ":" + str(round(v)) for h, v in sorted(horas.items())))
    except Exception as exc:
        print("metricas_erro=" + type(exc).__name__)
    print("DIAG_REDE_SOMENTE_LEITURA=1")


if __name__ == "__main__":
    try:
        main()
    except RuntimeError as exc:
        print("::error::" + str(exc)); sys.exit(1)
    except Exception as exc:
        print("::error::Diagnostico interrompido: " + type(exc).__name__); sys.exit(1)
