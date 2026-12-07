#!/usr/bin/env python3
"""Radar DizTudo — download dos PDFs e páginas oficiais do lote curado."""
import concurrent.futures,hashlib,json,re,time
from pathlib import Path
from urllib.parse import urlsplit
from urllib.request import Request,build_opener,HTTPRedirectHandler
from urllib.error import HTTPError
ROOT=Path(__file__).resolve().parents[1]
OUT=Path("radar-nacional");OUT.mkdir(exist_ok=True)
seed=json.loads((ROOT/"migrations/radar/lote-nacional-2026-12-07.json").read_text())
tasks={}
for c in seed:
    for e in c["events"]:
        for url,nome,tipo in [(e["url"],e["title"],"html"),*e.get("docs",[])]:
            tasks.setdefault(url,{"url":url,"nome":nome,"tipo":tipo,"vinculos":[]})["vinculos"].append(c["key"]+":"+e["id"])
hosts={urlsplit(x).hostname for x in tasks}
def allowed(u):
    p=urlsplit(u)
    return p.scheme=="https" and p.hostname in hosts and not p.username and not p.password and p.port is None
class Redirect(HTTPRedirectHandler):
    def redirect_request(self,req,fp,code,msg,headers,newurl):
        if not allowed(newurl):raise ValueError("Redirecionamento fora das fontes")
        return super().redirect_request(req,fp,code,msg,headers,newurl)
def collect(t):
    m=dict(t)
    try:
        if not allowed(t["url"]):raise ValueError("URL inválida")
        limit=30*1024*1024 if t["tipo"]=="pdf" else 3*1024*1024
        for i in range(2):
            try:
                with build_opener(Redirect()).open(Request(t["url"],headers={"User-Agent":"Radar DizTudo/0.7","Accept":"*/*"}),timeout=25) as r:
                    raw=r.read(limit+1);mime=r.headers.get_content_type();final=r.geturl()
                break
            except HTTPError as e:
                if i or e.code not in (429,500,502,503,504):raise
                time.sleep(2)
        if len(raw)>limit:raise ValueError("Limite excedido")
        if t["tipo"]=="pdf":
            if not raw.startswith(b"%PDF-") or b"%%EOF" not in raw[-4096:]:raise ValueError("Resposta não é PDF válido")
            ext="pdf"
        else:
            if mime!="text/html" or len(raw)<300 or not re.search(r"concurso|contrata|portaria",raw.decode("utf-8","replace"),re.I):raise ValueError("Página sem evidência textual mínima")
            ext="html"
        sha=hashlib.sha256(raw).hexdigest();name=sha+"."+ext
        (OUT/name).write_bytes(raw)
        m.update(estado="baixado",sha256=sha,bytes=len(raw),arquivo=name,mime=mime,url_final=final)
    except Exception as e:m.update(estado="falha",erro=str(e)[:400])
    return m
# Limitar concorrência e manter manifesto também das falhas.
with concurrent.futures.ThreadPoolExecutor(max_workers=3) as pool:
    manifest=list(pool.map(collect,tasks.values()))
(OUT/"manifesto.json").write_text(json.dumps(manifest,ensure_ascii=False,indent=2))
for m in manifest:print("RADAR_META:"+json.dumps(m,ensure_ascii=False),flush=True)
print("RADAR_TOTAL:"+json.dumps({"tentativas":len(manifest),"baixados":sum(m["estado"]=="baixado" for m in manifest)}),flush=True)
