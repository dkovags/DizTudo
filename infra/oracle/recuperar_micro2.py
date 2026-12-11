"""PD0031: recuperação da micro-2 autorizada no chat em 11/12/2026 (segunda reinicialização controlada).

1. Executa o diagnóstico somente leitura existente. Se o SSH responder com a chave fixada, não reinicia.
2. Só envia SOFTRESET se o sintoma conhecido persistir: TCP 22 aceito e nenhuma chave de host recebida.
3. Uma única solicitação, sem RESET, sem repetição; depois confirma reinício pelo uptime e a mesma chave.
"""
import os
import subprocess
import sys
import time

import oci
from diagnostico_recuperacao_pg17 import require, all_rows, NAME, ROOT

DIAG = str(ROOT / "diagnostico_recuperacao_pg17.py")

def diagnostico():
    r = subprocess.run([sys.executable, "-u", DIAG], capture_output=True, text=True, timeout=240)
    print(r.stdout, end="", flush=True)
    return r.returncode, r.stdout.splitlines()

def sintoma_conhecido(lines):
    tcp_ok = "tcp22_connected=1" in lines
    keys = [l for l in lines if l.startswith("host_keys_received=")]
    return tcp_ok and bool(keys) and all(l == "host_keys_received=0" for l in keys)

def main():
    require(os.environ.get("GITHUB_RUN_ATTEMPT") == "1" and
            os.environ.get("GITHUB_RUN_NUMBER") == "1" and
            os.environ.get("GITHUB_REF") == "refs/heads/main" and
            os.environ.get("GITHUB_EVENT_NAME") == "push",
            "Autorizacao de uso unico: repeticao bloqueada.")
    cfg = oci.config.from_file()
    require(cfg["region"] == "sa-saopaulo-1", "Regiao inesperada.")
    print("FASE=diagnostico_previo", flush=True)
    code, lines = diagnostico()
    if code == 0:
        print("SSH_RESPONDEU_SEM_REINICIO=1", flush=True)
        return
    if not sintoma_conhecido(lines):
        raise RuntimeError("Falha diferente do sintoma conhecido (banner sem chave); nenhum reinicio.")
    client = oci.core.ComputeClient(cfg, timeout=(10, 35), retry_strategy=oci.retry.NoneRetryStrategy())
    rows = [i for i in all_rows(client.list_instances, os.environ["TENANCY"])
            if i.display_name == NAME and i.lifecycle_state != "TERMINATED"]
    require(len(rows) == 1, "Identidade da micro-2 nao confirmada.")
    vm = rows[0]
    require(vm.shape == "VM.Standard.E2.1.Micro" and vm.lifecycle_state == "RUNNING",
            "Estado ou shape inesperado; nenhuma acao.")
    print("FASE=softreset; TARGET=micro-2; ACTION=SOFTRESET", flush=True)
    started = time.monotonic()
    resp = client.instance_action(vm.id, "SOFTRESET",
                                  opc_retry_token="diztudo-pd0031-softreset-20261211-02",
                                  retry_strategy=oci.retry.NoneRetryStrategy())
    print("SOFTRESET_ACCEPTED=" + str(resp.status), flush=True)
    time.sleep(60)
    deadline = started + 22 * 60
    while time.monotonic() < deadline:
        vm = client.get_instance(vm.id).data
        require(vm.display_name == NAME and vm.shape == "VM.Standard.E2.1.Micro",
                "Identidade inesperada apos reinicio.")
        print("lifecycle=" + vm.lifecycle_state, flush=True)
        if vm.lifecycle_state == "RUNNING":
            print("FASE=diagnostico_pos_reinicio", flush=True)
            code, lines = diagnostico()
            keys = [l for l in lines if l.startswith("host_keys_received=")]
            if any(l != "host_keys_received=0" for l in keys) and "host_key_expected_seen=1" not in lines:
                raise RuntimeError("Identidade SSH divergente; interrompido sem alterar chave.")
            if code == 0:
                up = next((int(l.split("=")[1]) for l in lines if l.startswith("uptime_seconds=")), None)
                if up is not None and up <= time.monotonic() - started + 10:
                    print("REBOOT_AND_SSH_CONFIRMED=1", flush=True)
                    return
                print("SSH recuperado; reinicio ainda nao comprovado pelo uptime.", flush=True)
        time.sleep(30)
    raise RuntimeError("Prazo de verificacao encerrado; nao repetir SOFTRESET automaticamente.")

if __name__ == "__main__":
    try:
        main()
    except RuntimeError as exc:
        print("::error::" + str(exc))
        sys.exit(1)
    except oci.exceptions.ServiceError as exc:
        print("::error::OCI status=" + str(exc.status) + " code=" + str(exc.code))
        sys.exit(1)
    except Exception as exc:
        print("::error::Execucao interrompida: " + type(exc).__name__)
        sys.exit(1)
