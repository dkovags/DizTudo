"""PD0031: apaga a diztudo-micro-1 (antiga Systems) para recriá-la do zero com a chave versionada.

Decisão do Diego no chat em 11/12/2026 ("Recrie a vm" e, depois de ver as opções e o risco, "Recriar do zero"):
sem a chave privada da Systems e com o agente da Oracle sem responder, a VM é apagada junto com o disco e criada de
novo pelo provisionar.py, na sub-rede diztudo-publica (a mesma da micro-2), com Oracle Linux 9, 50 GB e a chave
diztudo-bd.pub. Antes de apagar, confere a identidade da VM e que o backup completo de hoje
(diztudo-micro-1-pre-resize-20261211) existe, está AVAILABLE e é deste mesmo disco; esse backup não é apagado.
Não mexe na micro-2, no Neon nem no cPanel. Uso único.
"""
import os
import sys
import time

import oci

NR = oci.retry.NoneRetryStrategy()
NAME = "diztudo-micro-1"
CRIADA = "2026-03-10"
BACKUP = "diztudo-micro-1-pre-resize-20261211"


def require(ok, msg):
    if not ok:
        raise RuntimeError(msg)


def listing(method, *args, **kwargs):
    return oci.pagination.list_call_get_all_results(method, *args, **kwargs).data


def main():
    cfg = oci.config.from_file()
    require(cfg["region"] == os.environ["REGIAO"] == "sa-saopaulo-1", "Regiao incorreta.")
    root = os.environ["TENANCY"]
    opts = dict(timeout=(10, 60), retry_strategy=NR)
    compute = oci.core.ComputeClient(cfg, **opts)
    block = oci.core.BlockstorageClient(cfg, **opts)
    vms = [v for v in listing(compute.list_instances, root) if v.display_name == NAME and v.lifecycle_state != "TERMINATED"]
    if not vms:
        print("MICRO1_ANTIGA=ausente; nada a apagar.")
        return
    require(len(vms) == 1, "micro-1 duplicada; nada apagado.")
    vm = vms[0]
    require(vm.shape == "VM.Standard.E2.1.Micro" and vm.time_created.date().isoformat() == CRIADA,
            "Instancia nao e a antiga Systems (shape ou data divergente); nada apagado.")
    if vm.lifecycle_state != "TERMINATING":
        require(vm.lifecycle_state in ("RUNNING", "STOPPED"), "Estado inesperado: " + vm.lifecycle_state)
        att = [a for a in listing(compute.list_boot_volume_attachments, vm.availability_domain, root, instance_id=vm.id)
               if a.lifecycle_state == "ATTACHED"]
        require(len(att) == 1, "Disco de inicializacao nao identificado; nada apagado.")
        bks = [b for b in listing(block.list_boot_volume_backups, root, boot_volume_id=att[0].boot_volume_id)
               if b.display_name == BACKUP and b.lifecycle_state == "AVAILABLE"]
        require(len(bks) == 1, "Backup completo de hoje nao confirmado; nada apagado.")
        print("BACKUP_CONFIRMADO: " + BACKUP + ", " + str(bks[0].size_in_gbs) + " GB, tipo " + str(bks[0].type) + "; fica guardado.")
        compute.terminate_instance(vm.id, preserve_boot_volume=False, retry_strategy=NR)
        print("MICRO1_ANTIGA=exclusao_solicitada (VM e disco; backup preservado)", flush=True)
    fim = time.monotonic() + 20 * 60
    while time.monotonic() < fim:
        time.sleep(20)
        estado = compute.get_instance(vm.id).data.lifecycle_state
        if estado == "TERMINATED":
            print("MICRO1_ANTIGA=apagada", flush=True)
            return
    raise RuntimeError("Exclusao solicitada, mas ainda nao confirmada em 20 min; o provisionador espera a transicao.")


if __name__ == "__main__":
    try:
        main()
    except (RuntimeError, oci.exceptions.ServiceError, oci.exceptions.RequestException) as e:
        print("::error::" + (str(e) if isinstance(e, RuntimeError) else "OCI: " + str(getattr(e, "code", type(e).__name__))))
        sys.exit(1)
