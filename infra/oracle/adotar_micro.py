"""Adoção pontual: altera exclusivamente o display_name da AMD Systems."""
import os
import sys
import oci

OLD = "Systems"
NEW = "diztudo-micro-1"
SHAPE = "VM.Standard.E2.1.Micro"
NO_RETRY = oci.retry.NoneRetryStrategy()

def require(condition, message):
    if not condition:
        raise RuntimeError(message)

def main():
    cfg = oci.config.from_file()
    require(cfg["region"] == "sa-saopaulo-1" == os.environ["REGIAO"], "Região inesperada; nenhuma alteração.")
    root = os.environ["TENANCY"]
    client = oci.core.ComputeClient(cfg, timeout=(10,60), retry_strategy=NO_RETRY)
    rows = oci.pagination.list_call_get_all_results(client.list_instances, root).data
    active = [i for i in rows if i.lifecycle_state != "TERMINATED"]
    source = [i for i in active if i.display_name == OLD]
    target = [i for i in active if i.display_name == NEW]
    require(len(source)<=1 and len(target)<=1, "Nomes duplicados; nenhuma alteração.")
    if not source and len(target)==1:
        require(target[0].shape==SHAPE and target[0].lifecycle_state=="RUNNING", "Destino existente incompatível.")
        print("Destino já existe e está RUNNING; nenhuma alteração efetuada nesta rodada.")
        return
    require(len(source)==1 and not target, "Origem ou destino não corresponde à autorização; nenhuma alteração.")
    vm = source[0]
    require(vm.shape == SHAPE and vm.lifecycle_state=="RUNNING", "A origem não é a AMD operacional esperada.")
    require(vm.time_created is not None and vm.time_created.date().isoformat()=="2026-03-10", "Data de criação não corresponde ao inventário; nenhuma alteração.")
    before = client.get_instance(vm.id, retry_strategy=NO_RETRY)
    b = before.data
    require(b.display_name==OLD and b.shape==SHAPE and b.lifecycle_state=="RUNNING", "Estado mudou durante a conferência.")
    etag = before.headers.get("etag")
    require(bool(etag), "ETag ausente; não alterar sem proteção concorrente.")
    print("Origem única validada: AMD Micro RUNNING, criada em 10/03/2026.")
    try:
        client.update_instance(b.id, oci.core.models.UpdateInstanceDetails(display_name=NEW),
                               if_match=etag, retry_strategy=NO_RETRY)
    except (oci.exceptions.ServiceError, oci.exceptions.RequestException) as e:
        print("Resposta da atualização não conclusiva: "+str(getattr(e,"code",type(e).__name__))+". Verificando sem repetir.")
    a = client.get_instance(b.id, retry_strategy=NO_RETRY).data
    require(a.id==b.id and a.display_name==NEW and a.shape==b.shape and a.lifecycle_state=="RUNNING",
            "Renomeação ainda não confirmada; nenhuma segunda tentativa automática.")
    require(a.time_created==b.time_created and a.availability_domain==b.availability_domain and a.compartment_id==b.compartment_id,
            "Metadados divergentes; revisão necessária.")
    print("RENOMEACAO_CONFIRMADA: Systems -> diztudo-micro-1; mesma instância; RUNNING; shape e data preservados.")
    print("Somente display_name solicitado; sem reboot, SSH, resize, troca de disco ou alteração de rede.")

if __name__ == "__main__":
    try:
        main()
    except (RuntimeError, oci.exceptions.ServiceError, oci.exceptions.RequestException) as e:
        if isinstance(e, RuntimeError):
            print("::warning::"+str(e))
        else:
            print("::warning::Consulta OCI interrompida: "+str(getattr(e,"code",type(e).__name__)))
        sys.exit(1)
