#!/usr/bin/env python3
"""Carga inicial MGI: baixa originais e gera manifesto para revisão, sem credenciais."""
import json, hashlib, re, sys
from pathlib import Path
from urllib.parse import urljoin, urlsplit
from urllib.request import build_opener, Request
from html.parser import HTMLParser
from radar_mgi import parse, norm
from radar_mgi_download import allowed, SafeRedirect, LIMIT

BASE="https://www.gov.br/gestao/pt-br/acesso-a-informacao/servidores/concursos-publicos/autorizacoes-e-provimentos"

class Links(HTMLParser):
    def __init__(self):
        super().__init__(); self.links=[]; self.cur=None
    def handle_starttag(self, tag, attrs):
        if tag=="a": self.cur=[dict(attrs).get("href",""),""]
    def handle_data(self, data):
        if self.cur is not None: self.cur[1]+=data
    def handle_endtag(self, tag):
        if tag=="a" and self.cur is not None:
            self.links.append(self.cur); self.cur=None

def main():
    out=Path(sys.argv[1]);out.mkdir(parents=True,exist_ok=True)
    # Página oficial é fixa; downloads e redirecionamentos são restritos pelo coletor.
    from urllib.request import urlopen
    with urlopen(Request(BASE,headers={"User-Agent":"DizTudo Radar/0.3"}),timeout=60) as r:
        page=r.read(5*1024**2+1)
    if len(page)>5*1024**2: raise ValueError("Pagina excede limite")
    p=Links();p.feed(page.decode("utf-8",errors="replace"))
    manifest=[]; failed=0
    for year in (2024,2025,2026):
        item={"ano":year};manifest.append(item)
        try:
            urls=set()
            for href,label in p.links:
                u=urljoin(BASE,href)
                if allowed(u) and str(year) in norm(label) and ("autoriz" in norm(label) or "provimento" in norm(label)):
                    urls.add(u.removesuffix("/view"))
            if len(urls)!=1: raise ValueError(f"Esperado um link oficial inequívoco, encontrados {len(urls)}")
            url=urls.pop()
            if url.lower().endswith(".xlsx"): url+="/@@download/file"
            item["url"]=url
            with build_opener(SafeRedirect()).open(Request(url,headers={"User-Agent":"DizTudo Radar/0.3"}),timeout=90) as r:
                raw=r.read(LIMIT+1)
            if len(raw)>LIMIT or not raw.startswith(b"PK\x03\x04"): raise ValueError("Resposta não XLSX")
            path=out/f"mgi-{year}.xlsx";path.write_bytes(raw)
            item.update(arquivo=path.name,sha256=hashlib.sha256(raw).hexdigest(),bytes=len(raw))
            try:
                parsed=parse(raw)
            except ValueError:
                # Diagnóstico de cabeçalho, sem divulgar linhas de candidatos.
                from openpyxl import load_workbook
                import io
                wb=load_workbook(io.BytesIO(raw),data_only=True,keep_links=False)
                for ws in wb:
                    print(json.dumps({"ano":year,"aba":ws.title,"dimensoes":[ws.max_row,ws.max_column],"cabecalhos":[[str(v) if v is not None else "" for v in row] for row in ws.iter_rows(max_row=min(ws.max_row,5),max_col=min(ws.max_column,15),values_only=True)]},ensure_ascii=False),flush=True)
                raise
            (out/f"mgi-{year}.json").write_text(json.dumps(parsed,ensure_ascii=False,indent=2),encoding="utf-8")
            item.update(cargos=len(parsed["linhas"]),ignoradas=len(parsed["ignoradas"]))
            if not parsed["linhas"]: raise ValueError("Nenhuma autorização reconhecida")
        except Exception as e:
            item["erro"]=str(e);failed+=1
        print(json.dumps(item,ensure_ascii=False),flush=True)
    (out/"manifesto.json").write_text(json.dumps(manifest,ensure_ascii=False,indent=2),encoding="utf-8")
    return 1 if failed else 0

if __name__=="__main__": raise SystemExit(main())
