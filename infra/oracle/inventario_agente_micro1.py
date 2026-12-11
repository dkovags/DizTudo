"""PD0031: inventário somente leitura da micro-1 pelo Run Command do agente da Oracle (11/12/2026).

A verificação de acesso (execução 48875605251) mostrou a chave SSH recusada, mas o plugin Run Command ligado e em
execução na micro-1. Este script manda pelo agente o mesmo inventário fixo de leitura de acesso_micro1.py e imprime só
as linhas saneadas. O agente roda como usuário sem privilégio, salvo se já houver sudo para ele; nada é instalado,
nenhuma chave, plugin, rede ou serviço é alterado.
"""
import base64
import gzip
import os
import sys
import time

import oci

from acesso_micro1 import NAME, NR, REMOTE, SAFE, require, vm_por_nome

M = oci.compute_instance_agent.models

# Limites do Run Command (documentação da Oracle): roteiro em texto até 4 KB e saída em texto só com o último 1 KB.
# Por isso o inventário vai em duas partes; cada uma segue compactada (gzip + base64) e a saída volta compactada,
# para ser aberta e saneada aqui no runner.
_CORTE = "for n in psql pg_dump php"
_CAB = "set -u\nexport LC_ALL=C\nexec 2>/dev/null\n"
PARTES = (REMOTE[:REMOTE.index(_CORTE)] + "echo DIAG_END\n",
          _CAB + "echo DIAG_BEGIN\n" + REMOTE[REMOTE.index(_CORTE):])


def roteiro(parte):
    b64 = base64.b64encode(gzip.compress(parte.encode(), 9, mtime=0)).decode()
    return ("#!/bin/bash\nexport LC_ALL=C\n"
            "if [ \"$(id -u)\" = 0 ]; then S=root; R=bash; elif sudo -n true 2>/dev/null; then S=1; R='sudo -n bash';"
            " else S=0; R=bash; fi\n"
            "{ echo sudo_agente=$S; echo '" + b64 + "' | base64 -d | gunzip | $R -s; } 2>/dev/null | gzip -9 | base64 -w0\n")


def abrir(texto):
    try:
        return gzip.decompress(base64.b64decode((texto or "").strip())).decode("utf-8", "replace").splitlines()
    except Exception:
        return None


def executar(agent, root, vm, texto, n):
    req = M.CreateInstanceAgentCommandDetails(
        compartment_id=root, display_name="DizTudo PD0031 micro-1 inventario somente leitura " + str(n),
        execution_time_out_in_seconds=600,
        target=M.InstanceAgentCommandTarget(instance_id=vm.id),
        content=M.InstanceAgentCommandContent(
            source=M.InstanceAgentCommandSourceViaTextDetails(text=texto),
            output=M.InstanceAgentCommandOutputViaTextDetails()))
    cmd = agent.create_instance_agent_command(req, retry_strategy=NR).data
    print("parte_" + str(n) + "_enviada=1", flush=True)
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
        print("parte_" + str(n) + "_estado=" + str(x.lifecycle_state), flush=True)
        print("parte_" + str(n) + "_codigo=" + str(getattr(x.content, "exit_code", None)), flush=True)
        linhas = abrir(getattr(x.content, "text", None))
        if linhas is None:
            print("parte_" + str(n) + "_saida=ilegivel", flush=True)
            return False
        for l in linhas:
            if SAFE.fullmatch(l):
                print(l, flush=True)
        return "DIAG_END" in linhas
    print("parte_" + str(n) + "_saida=agente_sem_resposta", flush=True)
    return False


def main():
    cfg = oci.config.from_file()
    require(cfg["region"] == "sa-saopaulo-1" == os.environ["REGIAO"], "Regiao inesperada.")
    root = os.environ["TENANCY"]
    opts = dict(timeout=(10, 35), retry_strategy=NR)
    compute = oci.core.ComputeClient(cfg, **opts)
    agent = oci.compute_instance_agent.ComputeInstanceAgentClient(cfg, **opts)
    vm = vm_por_nome(compute, root, NAME)
    require(vm.shape == "VM.Standard.E2.1.Micro" and vm.lifecycle_state == "RUNNING", "micro-1 com shape ou estado inesperado.")
    textos = [roteiro(p) for p in PARTES]
    require(all(len(t.encode()) < 4000 for t in textos), "Roteiro acima do limite de 4 KB do Run Command.")
    ok = [executar(agent, root, vm, t, n) for n, t in enumerate(textos, 1)]
    print("INVENTARIO_MICRO1=" + ("completo" if all(ok) else "incompleto"))

if __name__ == "__main__":
    try:
        main()
    except RuntimeError as exc:
        print("::error::" + str(exc)); sys.exit(1)
    except oci.exceptions.ServiceError as exc:
        print("::error::OCI recusou: " + str(exc.code)); sys.exit(1)
    except Exception as exc:
        print("::error::Inventario interrompido: " + type(exc).__name__); sys.exit(1)
