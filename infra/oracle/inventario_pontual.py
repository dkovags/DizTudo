# Diagnóstico pontual de inventário OCI, exclusivamente leitura.
import os,json,subprocess,base64,re
from cryptography.hazmat.primitives import serialization,hashes
from cryptography.hazmat.primitives.asymmetric import padding
from cryptography.hazmat.primitives.ciphers.aead import AESGCM
root=os.environ["TENANCY"]
home=os.environ["REGIAO"]
errors=[]
def read(region,*args):
    try:
        p=subprocess.run(["oci","--region",region,"--output","json","--max-retries","1",*args],capture_output=True,text=True,timeout=55)
        if p.returncode:
            m=re.search(r'"code"\s*:\s*"([^"]+)"',p.stderr+p.stdout)
            errors.append({"region":region,"operation":" ".join(args[:3]),"code":m.group(1) if m else "CLIError"})
            return None
        return json.loads(p.stdout)["data"]
    except Exception as e:
        errors.append({"region":region,"operation":" ".join(args[:3]),"code":type(e).__name__})
        return None
regions=read(home,"iam","region-subscription","list","--all")
comps=read(home,"iam","compartment","list","-c",root,"--compartment-id-in-subtree","true","--access-level","ACCESSIBLE","--all")
cs=[{"id":root,"name":"root"}]+[{"id":c["id"],"name":c["name"]} for c in (comps or []) if c.get("lifecycle-state")=="ACTIVE"]
rs=[r["region-name"] for r in (regions or []) if r.get("status")=="READY"] or [home]
result={"regions":rs,"compartments":[c["name"] for c in cs],"instances":[],"volumes":[],"limits":[],"errors":errors,"coverage":[]}
for region in rs:
    ads=read(region,"iam","availability-domain","list","-c",root) or []
    for c in cs:
        cid=c["id"]
        v=read(region,"compute","instance","list","-c",cid,"--all")
        result["coverage"].append({"region":region,"compartment":c["name"],"instances":v is not None})
        for i in v or []:
            if i.get("lifecycle-state")=="TERMINATED": continue
            result["instances"].append({"region":region,"compartment":c["name"],"name":i.get("display-name"),"state":i.get("lifecycle-state"),"shape":i.get("shape"),"config":i.get("shape-config"),"created":i.get("time-created")})
        for ad in ads:
            n=ad["name"]
            for typ in ("boot-volume","volume"):
                vv=read(region,"bv",typ,"list","-c",cid,"--availability-domain",n,"--all")
                for b in vv or []:
                    if b.get("lifecycle-state")=="TERMINATED": continue
                    result["volumes"].append({"region":region,"compartment":c["name"],"type":typ,"name":b.get("display-name"),"state":b.get("lifecycle-state"),"size_gb":b.get("size-in-gbs"),"created":b.get("time-created")})
    for ad in ads:
        for service,limit in [("compute","standard-a1-core-count"),("compute","standard-a1-memory-count"),("compute","standard-e2-micro-core-count"),("block-storage","total-storage-gb")]:
            d=read(region,"limits","resource-availability","get","-c",root,"--service-name",service,"--limit-name",limit,"--availability-domain",ad["name"])
            if d: result["limits"].append({"region":region,"limit":limit,"used":d.get("used"),"available":d.get("available")})
# O repositório é público: publicar somente resultado cifrado, nunca inventário em texto aberto.
key=AESGCM.generate_key(bit_length=256)
nonce=os.urandom(12)
cipher=AESGCM(key).encrypt(nonce,json.dumps(result,ensure_ascii=False).encode(),None)
pub=serialization.load_pem_public_key("-----BEGIN PUBLIC KEY-----\nMIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAvdkopiZXWGadfCmSTqdw\nsdjXCeQqZtJjrag89bmC7/ZH2XIDlIBwB4Ut8OEgppjG0uS8nWbLvt1saSPMTbN0\nyfIdPw28rbjFl1+xIj/1h76dLKbih2+1t0Rnve6RdgmmIMJ73xaWBKeUY260qIg2\nDdgw8ho34JpxyjMdQWGWOkGqNQgkLjpOoH/LWBNVUUE0oXhLcClX81OmsxzaEnDU\nPKDBsPlYC6Q4h5T4+SIJ1AbMCvru3XLKRUhYFoIpjStd4WDY8+Z5XD3pshcc/K7j\nu1ztjlxfUbGYzJw6PxjhLJANqqlCzIrOqR937QxWfhFzLBzKr17Bhw0b91YxH8aY\nWwIDAQAB\n-----END PUBLIC KEY-----".encode())
wrapped=pub.encrypt(key,padding.OAEP(mgf=padding.MGF1(hashes.SHA256()),algorithm=hashes.SHA256(),label=None))
print("INVENTARIO_CIFRADO="+base64.b64encode(wrapped+nonce+cipher).decode())
print("Inventário somente leitura finalizado. Resultado cifrado; não contém credenciais.")
