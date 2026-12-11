"""PD0031: reinício controlado único, autorizado em chat, exclusivamente micro-2."""
import os
import subprocess
import sys
import time
import oci
from diagnostico_recuperacao_pg17 import require, all_rows, NAME, ROOT

def main():
    cfg = oci.config.from_file()
    require(cfg["region"] == "sa-saopaulo-1", "Regiao inesperada.")
    require(os.environ.get("GITHUB_RUN_ATTEMPT") == "1" and
            os.environ.get("GITHUB_RUN_NUMBER") == "1" and
            os.environ.get("GITHUB_REF") == "refs/heads/main" and
            os.environ.get("GITHUB_EVENT_NAME") == "push",
            "Autorizacao de reinicio unica: repeticao bloqueada.")
    client = oci.core.ComputeClient(cfg, timeout=(10, 35), retry_strategy=oci.retry.NoneRetryStrategy())
    rows = [i for i in all_rows(client.list_instances, os.environ["TENANCY"])
            if i.display_name == NAME and i.lifecycle_state != "TERMINATED"]
    require(len(rows) == 1, "Identidade da micro-2 nao confirmada.")
    vm = rows[0]
    require(vm.shape == "VM.Standard.E2.1.Micro" and vm.lifecycle_state == "RUNNING",
            "Estado ou shape inesperado; nenhuma acao.")
    # Uma única solicitação; não enviar RESET nem repetir após timeout.
    print("TARGET=micro-2; ACTION=SOFTRESET", flush=True)
    started = time.monotonic()
    response = client.instance_action(vm.id, "SOFTRESET",
                                      opc_retry_token="diztudo-pd0031-softreset-20261211-01",
                                      retry_strategy=oci.retry.NoneRetryStrategy())
    print("SOFTRESET_ACCEPTED=" + str(response.status), flush=True)
    time.sleep(45)
    deadline = started + 19 * 60
    while time.monotonic() < deadline:
        vm = client.get_instance(vm.id).data
        require(vm.display_name == NAME and vm.shape == "VM.Standard.E2.1.Micro",
                "Identidade inesperada apos reinicio.")
        print("lifecycle=" + vm.lifecycle_state, flush=True)
        if vm.lifecycle_state == "RUNNING":
            # Diagnóstico somente leitura existente, com chave de host fixada.
            result = subprocess.run([sys.executable, "-u", str(ROOT / "diagnostico_recuperacao_pg17.py")],
                                    capture_output=True, text=True, timeout=220)
            print(result.stdout, end="", flush=True)
            if "host_keys_received=" in result.stdout and "host_key_expected_seen=0" in result.stdout:
                if any(line.startswith("host_keys_received=") and line != "host_keys_received=0"
                       for line in result.stdout.splitlines()) and "host_key_expected_seen=1" not in result.stdout:
                    raise RuntimeError("Identidade SSH divergente; interrompido sem alterar chave.")
            if result.returncode == 0:
                uptime = next((int(x.split("=")[1]) for x in result.stdout.splitlines()
                               if x.startswith("uptime_seconds=")), None)
                if uptime is not None and uptime <= time.monotonic() - started + 10:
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
