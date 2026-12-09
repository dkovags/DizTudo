import sys,re,json
T='/home/claude/editais/iades/texto'
o=json.load(open('triagem.json'))
alvo=[d for d in o if d['iades'] and d['sec'] and d['tipo'] in('concurso/seleção','retificação')]
alvo.sort(key=lambda d:-d['ev'])
A1=re.compile(r'^\s*(?:(?:[\dIVX]+(?:\.\d+)*\.?|\(?[A-Za-z]\)|[A-Z]\.\d+)\s+)?(?P<n>[^\d(][^()]{2,110}?)\s*\(\s*c[óo]d(?:igo|\.)?\s*:?\s*(?P<c>\d{3})\s*\)',re.I)
A2=re.compile(r'^\s*(?P<c>\d{3})\s*(?:[–\-—:]\s*|\s+)(?P<n>[A-ZÁÉÍÓÚÂÊÔÃÕÇ][^\d]{3,110}?)(?:[.:]\s+\d|[.:]?\s*$)')
tot=[0,0,0,0]
for d in alvo:
    L=open(f"{T}/{d['id']}.txt",encoding='utf-8',errors='replace').read().split('\n')
    a,f=d['sec']; S=L[a:f]
    anc=[]
    for k,l in enumerate(S):
        m=A1.match(l) or A2.match(l)
        if m: anc.append((k,m.group('c'),m.group('n').strip()))
    cods=sorted(set(c for _,c,_ in anc))
    # lacunas: por centena, esperado = max-min+1
    esp=0
    for h in set(c[0] for c in cods):
        g=[int(c) for c in cods if c[0]==h]; esp+=max(g)-min(g)+1
    corpo=set(re.findall(r'c[óo]d(?:igo|\.)?\s*:?\s*(\d{3})\s*\)',"\n".join(L[:a]),re.I))
    st='ANCORA OK' if cods and len(cods)>=esp*0.9 else ('ANCORA PARCIAL' if cods else 'SEM CÓDIGO')
    i={'ANCORA OK':0,'ANCORA PARCIAL':1,'SEM CÓDIGO':2}[st]; tot[i]+=1
    print(d['id'],d['orig'][:6],d['ano'],f"ev{d['ev']:3d}",f"{st:14s}",f"códigos {len(cods):3d} esperado {esp:3d} corpo {len(corpo):3d} em comum {len(corpo&set(cods)):3d}",'|',anc[0][2][:38] if anc else '')
    d['anc']=st
print(tot)
import collections
c=collections.Counter(); e=collections.Counter()
for d in alvo: c[d['anc']]+=1; e[(d['anc'],d['orig'])]+=d['ev']
print(c); print(e)
