#!/usr/bin/env python3
"""Carga piloto DOU/PNCP. Preserva bytes originais e manifesto; não afirma vigência pré-edital."""
import base64, hashlib, json, re, time
from pathlib import Path
from urllib.parse import urlsplit, urlencode
from urllib.request import Request, build_opener, HTTPRedirectHandler
from urllib.error import HTTPError

OUT=Path("radar-oficial"); OUT.mkdir(exist_ok=True)
HOSTS={"www.in.gov.br","in.gov.br","pncp.gov.br"}
LIMIT=30*1024**2
MAN=[]

def allowed(url):
    u=urlsplit(url)
    return u.scheme=="https" and u.netloc in HOSTS and not u.fragment

class Redirect(HTTPRedirectHandler):
    def redirect_request(self,req,fp,code,msg,headers,newurl):
        if not allowed(newurl): raise ValueError("Redirecionamento fora das fontes oficiais")
        return super().redirect_request(req,fp,code,msg,headers,newurl)

def get(url,limit=LIMIT):
    if not allowed(url): raise ValueError("URL fora das fontes oficiais")
    for attempt in range(2):
        try:
            with build_opener(Redirect()).open(Request(url,headers={"User-Agent":"DizTudo Radar/0.4","Accept":"*/*"}),timeout=25) as r:
                data=r.read(limit+1); mime=r.headers.get_content_type()
            if len(data)>limit: raise ValueError("Arquivo excede limite")
            return data,mime
        except HTTPError as e:
            if e.code not in (429,500,502,503,504) or attempt: raise
            time.sleep(2)
    raise RuntimeError("HTTP sem resposta")

def save(raw,meta,ext):
    sha=hashlib.sha256(raw).hexdigest()
    name=sha+"."+ext
    (OUT/name).write_bytes(raw)
    meta.update(sha256=sha,bytes=len(raw),arquivo=name,estado="baixado")
    MAN.append(meta)

def fail(meta,e):
    MAN.append(dict(meta,estado="falha",erro=str(e)[:300]))

def dou():
    links=set()
    for p in Path("lote").glob("mgi-*.json"):
        for row in json.loads(p.read_text())["linhas"]:
            links.update(x for x in row["links_dou"] if allowed(x) and urlsplit(x).netloc in {"in.gov.br","www.in.gov.br"})
    for url in sorted(links):
        m={"fonte":"DOU","url":url,"tipo":"pagina_oficial"}
        try:
            raw,mime=get(url,3*1024**2)
            # Exigir conteúdo de publicação, não apenas página de erro ou bloqueio.
            text=raw.decode("utf-8",errors="replace")
            if mime!="text/html" or not re.search(r"texto-dou|artigo-dou|dou-paragraph|publicado em:",text,re.I):
                raise ValueError("Página sem marcador de artigo DOU")
            save(raw,m,"html")
        except Exception as e: fail(m,e)
        time.sleep(.15)

def pncp_json(path,params=None):
    url="https://pncp.gov.br/api/"+path+("?" + urlencode(params) if params else "")
    raw,_=get(url,15*1024**2)
    return json.loads(raw) if raw else {}

def pncp():
    # Piloto explícito: uma data, até 10 páginas por modalidade; não equivale a cobertura nacional.
    for tipo,mod in [("contrato",None),("compra",8),("compra",9)]:
        pages=0; hits=0; total=None
        for page in range(1,11):
            try:
                params={"dataInicial":"20261201","dataFinal":"20261201","pagina":page,"tamanhoPagina":100}
                if mod is not None: params["codigoModalidadeContratacao"]=mod
                result=pncp_json("consulta/v1/"+("contratos" if tipo=="contrato" else "contratacoes/publicacao"),params)
                total=int(result.get("totalPaginas",0)); pages=page
                for a in result.get("data",[]):
                    obj=str(a.get("objetoContrato") or a.get("objetoCompra") or "")
                    if not re.search(r"concurso[s]?\s+p[uú]blico[s]?|provimento\s+de\s+cargos",obj,re.I): continue
                    if re.search(r"concurso\s+(?:de\s+)?(?:projetos|fotografia|cultural|liter[aá]rio|arquitetura)",obj,re.I): continue
                    cnpj=str(a.get("orgaoEntidade",{}).get("cnpj",""))
                    ano=a.get("anoContrato") or a.get("anoCompra")
                    seq=a.get("sequencialContrato") or a.get("sequencialCompra")
                    if not re.fullmatch(r"\d{14}",cnpj) or not isinstance(ano,int) or not isinstance(seq,int): continue
                    path=f"pncp/v1/orgaos/{cnpj}/"+("contratos" if tipo=="contrato" else "compras")+f"/{ano}/{seq}/arquivos"
                    url=f"https://pncp.gov.br/app/"+("contratos" if tipo=="contrato" else "editais")+f"/{cnpj}/{ano}/{seq}"
                    key=str(a.get("numeroControlePNCP") or f"{cnpj}/{tipo}/{ano}/{seq}")
                    m={"fonte":"PNCP","tipo":"contrato_publicado" if tipo=="contrato" else "contratacao_publicada","url":url,"identificador":key,"dados":a}
                    hits+=1
                    save(json.dumps(a,ensure_ascii=False,separators=(",",":")).encode(),m,"json")
                    try:
                        docs=pncp_json(path)
                        if isinstance(docs,dict): docs=docs.get("data",[])
                        for d in docs[:30]:
                            s=d.get("sequencialDocumento")
                            if not isinstance(s,int) or s<1: continue
                            du="https://pncp.gov.br/api/"+path+f"/{s}"
                            md={"fonte":"PNCP","tipo":"anexo","url":du,"identificador":key,"nome":d.get("titulo","")}
                            try:
                                raw,mime=get(du)
                                if raw.startswith(b"%PDF-") and b"%%EOF" in raw[-4096:]: save(raw,md,"pdf")
                                else: raise ValueError("Anexo não PDF; revisão necessária")
                            except Exception as e: fail(md,e)
                    except Exception as e: fail({"fonte":"PNCP","tipo":"lista_anexos","url":"https://pncp.gov.br/api/"+path,"identificador":key},e)
                if page>=total: break
                time.sleep(.2)
            except Exception as e:
                fail({"fonte":"PNCP","tipo":"consulta","modalidade":mod,"pagina":page},e);break
        print("RADAR_COBERTURA:"+json.dumps({"tipo":tipo,"modalidade":mod,"paginas":pages,"total_paginas":total,"atos":hits}),flush=True)

dou(); pncp()
(OUT/"manifesto.json").write_text(json.dumps(MAN,ensure_ascii=False,indent=2))
# Somente resumo e metadados; bytes originais ficam no artefato.
for m in MAN:
    print("RADAR_META:"+json.dumps({k:v for k,v in m.items() if k!="dados"},ensure_ascii=False),flush=True)
print("RADAR_TOTAL:"+json.dumps({"baixados":sum(x["estado"]=="baixado" for x in MAN),"falhas":sum(x["estado"]=="falha" for x in MAN)}),flush=True)
