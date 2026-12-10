#!/usr/bin/env python3
"""Download controlado de planilha MGI e chamada ao importador PHP."""
import argparse
import os
import subprocess
import tempfile
from pathlib import Path
from urllib.parse import urlsplit
from urllib.request import Request, build_opener, HTTPRedirectHandler
import re

LIMIT=30*1024**2

def allowed(url):
    u=urlsplit(url)
    return (u.scheme=="https" and u.netloc=="www.gov.br" and
            bool(re.fullmatch(r"/(?:gestao|servidor)/pt-br/.*\.xlsx(?:/(?:view|@@download/file|%40%40download/file))?",u.path,re.I))
            and not u.query and not u.fragment)

class SafeRedirect(HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        if not allowed(newurl):
            raise ValueError("Redirecionamento fora da fonte permitida")
        return super().redirect_request(req,fp,code,msg,headers,newurl)

def main():
    p=argparse.ArgumentParser()
    p.add_argument("url")
    p.add_argument("--dry-run",action="store_true")
    a=p.parse_args()
    if not allowed(a.url):
        p.error("URL oficial XLSX MGI inválida")
    url=a.url.removesuffix("/view")
    if url.lower().endswith(".xlsx"):
        url+="/@@download/file"
    with tempfile.TemporaryDirectory(prefix="radar_mgi_") as tmp:
        name=urlsplit(url).path.split(".xlsx",1)[0].rsplit("/",1)[-1]+".xlsx"
        path=Path(tmp)/name
        with build_opener(SafeRedirect()).open(Request(url,headers={"User-Agent":"DizTudo Radar/0.2"}),timeout=60) as r:
            raw=r.read(LIMIT+1)
        if len(raw)>LIMIT or not raw.startswith(b"PK\x03\x04"):
            raise ValueError("Resposta não é XLSX ou excede limite")
        path.write_bytes(raw)
        script=Path(__file__).resolve().with_name("radar-mgi.php")
        cmd=["php",str(script)]+(["--dry-run"] if a.dry_run else [])+[str(path),url]
        return subprocess.run(cmd,check=False).returncode

if __name__=="__main__":
    raise SystemExit(main())
