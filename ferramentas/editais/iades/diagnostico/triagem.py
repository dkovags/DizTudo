import sys,re,os,json,collections
T='/home/claude/editais/iades/texto'
G={}
for g in open('/home/claude/editais/diag/grupos.txt').read().split():
    ids,ev,orig,ano,carr,bancas=g.split(':')
    for i in ids.split('+'): G[i]=dict(ev=int(ev),orig=orig,ano=int(ano),carr=int(carr),bancas=int(bancas),chave=ids.split('+')[0])
INI=re.compile(r'CONTE[ÚU]DOS? PROGRAM[ÁA]TICOS?|OBJETOS? DE AVALIA[ÇC][ÃA]O',re.I)
def secao(L):
    pos=[k for k,l in enumerate(L) if INI.search(l) and len(l.strip())<110]
    cand=[k for k in pos if re.search(r'ANEXO',L[k],re.I)] or [k for k in pos if re.match(r'\s*(\d+\.?\s*)?(DOS? )?(CONTE|OBJETOS)',L[k],re.I)]
    cand=[k for k in cand if len(L)-k>25]
    if not cand: return None
    # escolhe o início com mais linhas de conteúdo até o próximo ANEXO
    best=None
    for k in cand:
        f=len(L)
        for j in range(k+3,len(L)):
            if re.match(r'\s*ANEXO\s+[IVX\d]+\b',L[j]) and not INI.search(L[j]): f=j;break
        if best is None or f-k>best[1]-best[0]: best=(k,f)
    return best
P={'cod_traco':r'^\s*\d{3}\s*[–\-—]\s*[^\d\s]','letra_codigo':r'^\s*\(?[A-Z]\)\s*.{3,90}\(C[ÓO]DIGO\s*\d+','num_codigo':r'^\s*\d+(\.\d+)*\s+.{3,90}\(C[óo]digo\s*\d+\)','codigo_qualquer':r'\(C[ÓO]D(IGO|\.)?\s*:?\s*\d{2,4}\)','cargo_rot':r'^\s*(CARGO|EMPREGO|FUN[ÇC][ÃA]O|ESPECIALIDADE|[ÁA]REA)\s*(\d+)?\s*[:\-–]','romano':r'^\s*[IVX]+\.\d+\s+[A-ZÁÉÍÓÚ]','conh':r'CONHECIMENTOS (B[ÁA]SICOS|ESPEC[ÍI]FICOS|GERAIS|COMUNS)'}
def tipo(t,cab):
    c=cab.upper()
    if re.search(r'RESID[ÊE]NCIA',c): return 'residência'
    if re.search(r'VESTIBULAR|PROCESSO SELETIVO.{0,80}(MEDICINA|GRADUA|INGRESSO)|6º ANO|ALUNOS',c): return 'vestibular/escola'
    if len(t)<25000: return 'aviso curto'
    if re.search(r'RETIFICA',c[:1500]) : return 'retificação'
    return 'concurso/seleção'
out=[]
for f in sorted(os.listdir(T)):
    i=f[:-4]
    if i not in G: print('sem grupo',i); continue
    t=open(f'{T}/{f}',encoding='utf-8',errors='replace').read(); L=t.split('\n')
    iades=bool(re.search(r'\bIADES\b|Instituto Americano de Desenvolvimento',t))
    s=secao(L)
    d=dict(id=i,**G[i],chars=len(t),iades=iades,tipo=tipo(t,t[:5000]),sec=None)
    if s:
        S=L[s[0]:s[1]]; d['sec']=s; d['sec_linhas']=len(S)
        d['pad']={k:sum(1 for l in S if re.search(r,l)) for k,r in P.items()}
        cods_sec=set(re.findall(r'^\s*(\d{3})\s*[–\-—]',"\n".join(S),re.M))|set(re.findall(r'\(C[ÓO]DIGO\s*(\d{3})\)',"\n".join(S),re.I))
        cods_corpo=set(re.findall(r'\(C[ÓO]DIGO\s*(\d{3})\)',"\n".join(L[:s[0]]),re.I))|set(re.findall(r'^\s*(\d{3})\s*[–\-—]\s*[^\d\s]',"\n".join(L[:s[0]]),re.M))
        d['cods']=(len(cods_sec),len(cods_corpo),len(cods_sec&cods_corpo))
    else:
        d['obj_corpo']=len(re.findall(r'OBJETOS? DE AVALIA|CONTE[ÚU]DOS? PROGRAM',t,re.I))
    out.append(d)
json.dump(out,open('/home/claude/editais/diag/triagem.json','w'),ensure_ascii=False)
def agg(key):
    c=collections.OrderedDict()
    for d in out:
        k=key(d); a=c.setdefault(k,[0,0]); a[0]+=1; a[1]+=d['ev']
    for k,(n,e) in sorted(c.items(),key=lambda x:-x[1][1]): print(f'  {n:3d} docs {e:4d} ev  {k}')
print('total',len(out),sum(d['ev'] for d in out))
print('origem × menciona Iades × tipo'); agg(lambda d:(d['orig'],'iades' if d['iades'] else 'NÃO-iades',d['tipo']))
print('seção achada?'); agg(lambda d:(d['orig'],'iades' if d['iades'] else 'NÃO-iades',d['tipo'],'seção' if d['sec'] else 'sem seção'))
