import openpyxl, re, collections, json, sys
wb=openpyxl.load_workbook('planilha.xlsx',read_only=True)
R=lambda n: list(wb[n].iter_rows(values_only=True))
ordem=[n for n in wb.sheetnames]
over={}
for n in ordem:
    h=[str(x or '') for x in next(wb[n].iter_rows(values_only=True))]
    if 'Linha contextual v14' not in h: continue
    i=h.index('Linha contextual v14'); kc=[j for j,x in enumerate(h) if x.startswith('Chaves')][-1]
    pc=h.index('Parecer semântico proposto')
    for r in R(n)[1:]:
        if r[i] is None: continue
        over[int(float(r[i]))]=(n, r[pc], r[kc])   # a última aba (ordem da planilha) prevalece
v14=R('Validação contextual v14')
v12=R('Auditoria gestão e TI v12')
cat=R('Catálogo candidato v34')
codes={f"{r[0]}:{r[1]}":r for r in cat[1:] if r[0] and r[1]}
disc=set(r[0] for r in R('Disciplinas v34')[1:] if r[0])
reap=R('Reaproveitamento v31')
out=[]; st=collections.Counter(); stocc=collections.Counter()
def chaves(s):
    return [k.strip() for k in re.split(r'[;,]\s*', str(s or '')) if k.strip() and ':' in k]
for r in reap[1:]:
    rot,txt,occ,sit,orig,lin,grupo,enc=r[:8]
    if sit!='Par exato': continue
    lin=int(float(lin)); occ=int(float(occ))
    if orig=='v12':
        src=v12[lin-1]; parecer=src[4]; ks=chaves(src[5]); fonte=f'v12 linha {lin}'
        assert src[2]==txt, (txt, src[2])
    else:
        src=v14[lin-1]; assert src[1]==txt, (txt,src[1])
        if lin in over: fonte, parecer, k = over[lin][0], over[lin][1], over[lin][2]; ks=chaves(k)
        else: fonte, parecer, ks = 'v14', src[9], chaves(src[10])
    inval=[k for k in ks if k not in codes and k.split(':')[1] not in disc and k not in disc]
    if not ks: cls='sem chave (parecer sem destino)'
    elif inval: cls='chave fora do catálogo v34'
    else: cls='chaves válidas no catálogo v34'
    st[cls]+=1; stocc[cls]+=occ
    out.append(dict(rotulo=rot,texto=txt,ocorrencias=occ,fonte=fonte,parecer=parecer,chaves=ks,invalidas=inval,classe=cls))
json.dump(out,open('exatos.json','w'),ensure_ascii=False,default=str)
for k in st: print(k, st[k], stocc[k])
print(collections.Counter(str(o['parecer']) for o in out).most_common(15))
print(collections.Counter(o['fonte'].split(' linha')[0] for o in out).most_common(25))
