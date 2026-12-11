"""Ampliação pontual de boot volume 47 -> 50 GB, com backup gratuito verificado."""
import os, sys, time
import oci

NR = oci.retry.NoneRetryStrategy()
NAME = "diztudo-micro-1"
BACKUP = "diztudo-micro-1-pre-resize-20261211"
def require(ok, msg):
    if not ok: raise RuntimeError(msg)
def listing(method, *args, **kwargs):
    return oci.pagination.list_call_get_all_results(method, *args, **kwargs).data
def main():
    cfg = oci.config.from_file()
    require(cfg["region"] == os.environ["REGIAO"] == "sa-saopaulo-1", "Região incorreta.")
    root = os.environ["TENANCY"]
    compute = oci.core.ComputeClient(cfg, timeout=(10,60), retry_strategy=NR)
    block = oci.core.BlockstorageClient(cfg, timeout=(10,60), retry_strategy=NR)
    limits = oci.limits.LimitsClient(cfg, timeout=(10,60), retry_strategy=NR)
    identity = oci.identity.IdentityClient(cfg, timeout=(10,60), retry_strategy=NR)
    require(any(r.region_name==cfg["region"] and r.is_home_region for r in listing(identity.list_region_subscriptions, root)), "Região principal não confirmada.")
    vms = [v for v in listing(compute.list_instances, root) if v.display_name==NAME and v.lifecycle_state!="TERMINATED"]
    require(len(vms)==1, "Instância ausente ou duplicada.")
    vm = vms[0]
    require(vm.shape=="VM.Standard.E2.1.Micro" and vm.lifecycle_state=="RUNNING" and vm.time_created.date().isoformat()=="2026-03-10", "Instância divergente.")
    att = [a for a in listing(compute.list_boot_volume_attachments, vm.availability_domain, root, instance_id=vm.id) if a.lifecycle_state=="ATTACHED"]
    require(len(att)==1, "Volume de inicialização não identificado univocamente.")
    vid = att[0].boot_volume_id
    volume = block.get_boot_volume(vid).data
    require(volume.lifecycle_state=="AVAILABLE", "Volume ainda indisponível.")
    if volume.size_in_gbs==50:
        print("VOLUME_50GB_CONFIRMADO: volume já tem 50 GB; nenhuma alteração.")
        return
    require(volume.size_in_gbs==47 and not volume.boot_volume_replicas, "Tamanho ou replicação divergente.")
    def check_storage():
        ads = listing(identity.list_availability_domains, root)
        used = 0
        for ad in ads:
            q = limits.get_resource_availability("block-storage","total-storage-gb",root,availability_domain=ad.name).data
            require(isinstance(q.used,(int,float)) and q.used>=0, "Uso de armazenamento não verificável.")
            used += q.used
            if ad.name == vm.availability_domain:
                require(q.available is not None and q.available>=3, "Cota local insuficiente.")
        require(used+3<=200, "Expansão excederia 200 GB gratuitos.")
        print("Armazenamento contabilizado: "+str(used)+" GB; expansão de 3 GB dentro da franquia.")
    check_storage()
    backups = [b for b in listing(block.list_boot_volume_backups, root, boot_volume_id=vid) if b.display_name==BACKUP and b.lifecycle_state!="TERMINATED"]
    require(len(backups)<=1, "Backups homônimos; revisão necessária.")
    if backups:
        backup = backups[0]
    else:
        q = limits.get_resource_availability("block-storage","backup-count",root).data
        require(isinstance(q.used,(int,float)) and 0<=q.used<5 and q.available is not None and q.available>=1, "Franquia gratuita de cinco backups não confirmada; nenhuma ampliação.")
        backup = block.create_boot_volume_backup(oci.core.models.CreateBootVolumeBackupDetails(boot_volume_id=vid,display_name=BACKUP,type="FULL"), retry_strategy=NR).data
        print("Backup completo solicitado dentro da franquia gratuita.")
    deadline=time.monotonic()+25*60
    while backup.lifecycle_state!="AVAILABLE":
        require(backup.lifecycle_state in ("REQUEST_RECEIVED","CREATING") and time.monotonic()<deadline, "Backup ainda não disponível; nenhuma ampliação.")
        time.sleep(20)
        backup=block.get_boot_volume_backup(backup.id).data
    print("BACKUP_DISPONIVEL: backup completo confirmado.")
    check_storage()
    before=block.get_boot_volume(vid)
    require(before.data.size_in_gbs==47 and before.data.lifecycle_state=="AVAILABLE" and before.headers.get("etag"), "Volume mudou; não ampliar.")
    block.update_boot_volume(vid,oci.core.models.UpdateBootVolumeDetails(size_in_gbs=50),if_match=before.headers["etag"],retry_strategy=NR)
    for _ in range(24):
        after=block.get_boot_volume(vid).data
        if after.lifecycle_state=="AVAILABLE" and after.size_in_gbs==50:
            require(compute.get_instance(vm.id).data.lifecycle_state=="RUNNING","Volume ampliado; estado da VM requer conferência.")
            print("VOLUME_50GB_CONFIRMADO: mesmo volume, 50 GB, VM RUNNING.")
            print("Sistema de arquivos interno ainda não verificado. Nenhuma operação SSH.")
            return
        time.sleep(10)
    raise RuntimeError("Ampliação solicitada, mas ainda não confirmada.")
if __name__=="__main__":
    try: main()
    except (RuntimeError,oci.exceptions.ServiceError,oci.exceptions.RequestException) as e:
        print("::warning::"+(str(e) if isinstance(e,RuntimeError) else str(getattr(e,"code",type(e).__name__))))
        sys.exit(1)
