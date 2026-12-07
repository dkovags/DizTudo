import openpyxl, re, json, gzip, collections
wb=openpyxl.load_workbook('planilha.xlsx',read_only=True)
R=lambda n: list(wb[n].iter_rows(values_only=True))
txt=lambda v: None if v is None or str(v).strip() in ('','None') else str(v).strip()
def chaves(s): return [k.strip() for k in re.split(r'[;,]\s*', str(s or '')) if k.strip() and ':' in k and ' ' not in k.strip()]
disc=[dict(codigo=r[0],nome=r[1],area=txt(r[2]),uso=txt(r[3]),origem=txt(r[5])) for r in R('Disciplinas v34')[1:] if r[0]]
cat=[]
for r in [tuple(x)+(None,)*9 for x in R("Catálogo candidato v34")[1:]]:
    if not r[0] or not r[1]: continue
    niv=r[4]
    cat.append(dict(disciplina=r[0],codigo=str(r[1]),nome=str(r[2]),pai=txt(r[3]) if txt(r[3]) and not re.fullmatch(r'\d+(\.0)?',str(r[3])) else None,
        nivel=int(float(niv)) if txt(niv) and re.fullmatch(r'[\d.]+',str(niv)) else None,papel=txt(r[5]),elegivel=(str(r[6]).strip().lower()=='sim') if txt(r[6]) else None,
        origem=txt(r[7]),observacao=txt(r[8])))
pares={}
# 1) incremental (fila v31 revisada nas abas v32–v74)
fila=R('Fila incremental v31')
for n in wb.sheetnames:
    if n.startswith('Refinamentos'): continue
    h=[str(x or '') for x in next(wb[n].iter_rows(values_only=True))]
    if not h or not h[0].startswith('Linha fila v31'): continue
    ip=h.index('Parecer'); ik=[j for j,x in enumerate(h) if x.startswith('Chaves')][0]
    ic=[j for j,x in enumerate(h) if x.startswith('Conceito')]; ij=[j for j,x in enumerate(h) if x.startswith('Critério') or x=='Justificativa']
    for r in R(n)[1:]:
        if r[0] is None: continue
        lin=int(float(r[0])); f=fila[lin-1]
        pares[(f[0],f[1])]=dict(rotulo=f[0],texto=f[1],origem='incremental',fonte=f'{n} / fila v31 linha {lin}',parecer=txt(r[ip]),chaves=chaves(r[ik]),
            conceitos=txt(r[ic[0]]) if ic else None,justificativa=txt(r[ij[0]]) if ij else None,situacao='proposto',etapa=1,revisor='chatgpt')
n_inc=len(pares)
# 2) exatos (parecer mais recente resolvido)
for o in json.load(open('exatos.json')):
    k=(o['rotulo'],o['texto']); assert k not in pares
    pares[k]=dict(rotulo=o['rotulo'],texto=o['texto'],origem='exato',fonte=o['fonte'],parecer=o['parecer'],chaves=o['chaves'],conceitos=None,justificativa=None,situacao='pendente',etapa=None,revisor=None)
# 3) grupo e texto (parecer do grupo nas abas v9–v11)
P=lambda n:[tuple(x)+(None,)*9 for x in R(n)]
abas={'v9':P('Auditoria RLM v9'),'v10':P('Auditoria prioritária v10'),'v11':P('Auditoria complementar v11')}
for r in R('Reaproveitamento v31')[1:]:
    if r[3]!='Grupo e texto': continue
    cand=[x for x in abas[r[4]][1:] if (x[0]==r[1] if r[4]=='v9' else (x[1]==r[1] and x[0]==r[6]))]
    if len(cand)!=1: cand=[x for x in abas[r[4]][1:] if (x[0] if r[4]=='v9' else x[1])==r[1]]
    assert cand, (r[4], r[6], r[1])
    src=cand[0]
    if r[4]=='v9': t,par,ks,nm,obs=src[0],src[4],src[2],src[3],src[5]
    else: t,par,ks,nm,obs=src[1],src[3],src[4],src[5],src[7]
    assert t==r[1],(t,r[1])
    k=(r[0],r[1]); assert k not in pares
    pares[k]=dict(rotulo=r[0],texto=r[1],origem='grupo_texto',fonte=f'{r[4]} (grupo {r[6]})',parecer=txt(par),chaves=chaves(ks),conceitos=txt(nm),justificativa=txt(obs),situacao='pendente',etapa=None,revisor=None)
print('incremental',n_inc,'total',len(pares), collections.Counter(p['origem'] for p in pares.values()))
dados=dict(versao='v75',planilha='DizTudo – PD0022 – Taxonomia e auditoria consolidada',disciplinas=disc,catalogo=cat,pares=list(pares.values()))
raw=json.dumps(dados,ensure_ascii=False,separators=(',',':')).encode()
gzip.open('../../sementes/taxonomia_v75.json.gz','wb',9).write(raw)
print(len(disc),len(cat),len(raw))
codes=set(f"{c['disciplina']}:{c['codigo']}" for c in cat)|set(f"{d['codigo']}:{d['codigo']}" for d in disc)
orf=collections.Counter(); 
for p in pares.values():
    for k in p['chaves']:
        if k not in codes: orf[p['origem']]+=1
print('chaves fora do catálogo por origem', orf)
