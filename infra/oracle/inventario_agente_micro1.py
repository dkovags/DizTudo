"""PD0031: inventário somente leitura da micro-1 pelo Run Command do agente da Oracle (11/12/2026).

A verificação de acesso (execução 48875605251) mostrou a chave SSH recusada, mas o plugin Run Command ligado e em
execução na micro-1. Este script manda pelo agente o mesmo inventário fixo de leitura de acesso_micro1.py e imprime só
as linhas saneadas. O agente roda como usuário sem privilégio, salvo se já houver sudo para ele; nada é instalado,
nenhuma chave, plugin, rede ou serviço é alterado.
"""
import os
import sys
import time

import oci

from acesso_micro1 import NAME, NR, REMOTE, SAFE, require, vm_por_nome

M = oci.compute_instance_agent.models

SCRIPT = ("#!/bin/bash\nexport LC_ALL=C\n"
          "if [ \"$(id -u)\" = 0 ]; then echo sudo_agente=root; elif sudo -n true 2>/dev/null; then echo sudo_agente=1; "
          "else echo sudo_agente=0; fi\n"
          "if [ \"$(id -u)\" != 0 ] && sudo -n true 2>/dev/null; then\nsudo -n bash -s <<'__INV__'\n" + REMOTE +
          "__INV__\nelse\nbash -s <<'__INV__'\n" + REMOTE + "__INV__\nfi\n")


def main():
    cfg = oci.config.from_file()
    require(cfg["region"] == "sa-saopaulo-1" == os.environ["REGIAO"], "Regiao inesperada.")
    root = os.environ["TENANCY"]
    opts = dict(timeout=(10, 35), retry_strategy=NR)
    compute = oci.core.ComputeClient(cfg, **opts)
    agent = oci.compute_instance_agent.ComputeInstanceAgentClient(cfg, **opts)
    vm = vm_por_nome(compute, root, NAME)
    require(vm.shape == "VM.Standard.E2.1.Micro" and vm.lifecycle_state == "RUNNING", "micro-1 com shape ou estado inesperado.")
    req = M.CreateInstanceAgentCommandDetails(
        compartment_id=root, display_name="DizTudo PD0031 micro-1 inventario somente leitura",
        execution_time_out_in_seconds=600,
        target=M.InstanceAgentCommandTarget(instance_id=vm.id),
        content=M.InstanceAgentCommandContent(
            source=M.InstanceAgentCommandSourceViaTextDetails(text=SCRIPT),
            output=M.InstanceAgentCommandOutputViaTextDetails()))
    cmd = agent.create_instance_agent_command(req, retry_strategy=NR).data
    print("comando_enviado=1", flush=True)
    fim = time.monotonic() + 720
    while time.monotonic() < fim:
        time.sleep(15)
        try:
            x = agent.get_instance_agent_command_execution(cmd.id, vm.id, retry_strategy=NR).data
        except oci.exceptions.ServiceError as exc:
            if exc.status == 404:
                continue
            raise
        if x.lifecycle_state in ("ACCEPTED", "IN_PROGRESS", "PENDING", "CREATING"):
            continue
        print("comando_estado=" + str(x.lifecycle_state), flush=True)
        print("comando_saida_codigo=" + str(getattr(x.content, "exit_code", None)), flush=True)
        linhas = (getattr(x.content, "text", None) or "").splitlines()
        for l in linhas:
            if SAFE.fullmatch(l):
                print(l, flush=True)
        print("INVENTARIO_MICRO1=" + ("completo" if "DIAG_END" in linhas else "incompleto"))
        return
    print("INVENTARIO_MICRO1=agente_sem_resposta")


if __name__ == "__main__":
    try:
        main()
    except RuntimeError as exc:
        print("::error::" + str(exc)); sys.exit(1)
    except oci.exceptions.ServiceError as exc:
        print("::error::OCI recusou: " + str(exc.code)); sys.exit(1)
    except Exception as exc:
        print("::error::Inventario interrompido: " + type(exc).__name__); sys.exit(1)
