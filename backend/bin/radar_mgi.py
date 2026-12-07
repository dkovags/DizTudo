#!/usr/bin/env python3
"""Leitura conservadora do layouts MGI A:I e A:H. Dependência: openpyxl."""
import argparse
import datetime as dt
import hashlib
import io
import json
import re
import unicodedata
import zipfile
from pathlib import Path
from openpyxl import load_workbook

def norm(v):
    return " ".join("".join(c for c in unicodedata.normalize("NFKD", str(v or "")) if not unicodedata.combining(c)).casefold().split())

def text(v):
    return str(v).strip() if v is not None else ""

def date(v):
    if isinstance(v, (dt.datetime, dt.date)):
        return v.strftime("%Y-%m-%d")
    for fmt in ("%d/%m/%Y", "%Y-%m-%d"):
        try:
            return dt.datetime.strptime(text(v), fmt).strftime("%Y-%m-%d")
        except ValueError:
            pass
    return None

def parse(raw):
    if len(raw) > 30 * 1024**2:
        raise ValueError("XLSX excede limite")
    with zipfile.ZipFile(io.BytesIO(raw)) as z:
        if sum(i.file_size for i in z.infolist()) > 100 * 1024**2:
            raise ValueError("XLSX descompactado excede limite")
    wb = load_workbook(io.BytesIO(raw), data_only=True, keep_links=False)
    rows, skipped, headers = [], [], 0
    for ws in wb:
        if ws.max_row > 30000 or ws.max_column > 100:
            raise ValueError("Dimensões fora dos limites")
        header = None
        for i, cells in enumerate(ws.iter_rows(min_col=1,max_col=9,max_row=min(ws.max_row,50),values_only=True),1):
            n = [norm(x) for x in cells]
            if "orgao" in n[0] and "cargo" in n[2] and "escolaridade" in n[3] and "vaga" in n[4] and "ato" in n[5]:
                if "tipo" in n[8] and "link" in n[6]:
                    header=i; headers+=1; layout=9; break
                if "tipo" in n[7] or "autorizacao" in n[7]:
                    header=i; headers+=1; layout=8; break
        if header is None:
            continue
        # Expandir exclusivamente células mescladas verticais, sem propagar dados entre atos.
        merged={}
        for r in ws.merged_cells.ranges:
            if r.min_col==r.max_col and r.min_col in (1,2,6,7,8,9) and r.min_row>header:
                for j in range(r.min_row+1,r.max_row+1):
                    merged[j,r.min_col]=ws.cell(r.min_row,r.min_col).value
        for i, cells in enumerate(ws.iter_rows(min_row=header+1,max_col=layout,values_only=True),header+1):
            vals=[v if v is not None else merged.get((i,j)) for j,v in enumerate(cells,1)]
            if layout==9:
                a,b,c,d,e,f,link,area,h=vals
                g=None
            else:
                a,b,c,d,e,f,g,h=vals
                link=area=None
            kinds={norm(x) for x in text(h).splitlines()}
            kind=norm(h)
            allowed={"concurso publico","realizacao de concurso","realizacao de concurso publico","autorizacao de concurso publico","ateste orcamentario"}
            if not kinds.intersection(allowed-{"ateste orcamentario"}) or not kinds.issubset(allowed):
                if kind and "provimento" not in kind and "temporaria" not in kind:
                    skipped.append({"aba":ws.title,"linha":i,"motivo":"tipo nao reconhecido"})
                continue
            if not text(a) or not text(c) or not text(f) or norm(c) in ("total","subtotal","total geral"):
                skipped.append({"aba":ws.title,"linha":i,"motivo":"identificacao incompleta"}); continue
            if isinstance(e,(float,int)) and not isinstance(e,bool) and e>=0 and int(e)==e:
                vagas=int(e)
            elif re.fullmatch(r"\d+",text(e)):
                vagas=int(text(e))
            else:
                vagas=None
            cargos=[x.strip() for x in text(c).splitlines() if x.strip()]
            for cargo in cargos:
                rows.append({"orgao":text(a),"vinculo":text(b),"cargo":cargo,"escolaridade":{"ns":"Nível superior","ni":"Nível intermediário"}.get(norm(d),text(d) or None),"vagas":vagas if len(cargos)==1 else None,"vagas_conjunto":vagas if len(cargos)>1 else None,"cargos_conjunto":len(cargos),"ato":text(f),"data":date(g),"data_original":text(g),"links_dou":text(link).split(),"area_governamental":text(area),"tipo":text(h),"aba":ws.title,"linha":i})
    if not headers:
        raise ValueError("Layout MGI A:I ou A:H não reconhecido")
    return {"sha256":hashlib.sha256(raw).hexdigest(),"linhas":rows,"ignoradas":skipped}

if __name__=="__main__":
    p=argparse.ArgumentParser()
    p.add_argument("arquivo",type=Path)
    a=p.parse_args()
    print(json.dumps(parse(a.arquivo.read_bytes()),ensure_ascii=False))
