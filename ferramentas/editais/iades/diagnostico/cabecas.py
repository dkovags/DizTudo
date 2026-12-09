import sys,re,os
pasta=sys.argv[1]; ids=sys.argv[2].split(','); n=int(sys.argv[3]) if len(sys.argv)>3 else 22
INI=re.compile(r'CONTE[ÚU]DOS? PROGRAM[ÁA]TICOS?|OBJETOS? DE AVALIA[ÇC][ÃA]O|^\s*PROGRAMAS?\s*$',re.I)
MAI=r'A-ZÁÉÍÓÚÂÊÔÃÕÇÀ'
def cab(l):
    s=l.strip()
    if not s or len(s)>130: return False
    if re.match(r'P[áa]gina \d+',s): return False
    let=[c for c in s if c.isalpha()]
    if len(let)<4: return False
    up=sum(1 for c in let if c.isupper())/len(let)
    if up>0.85: return True
    if re.match(r'^(\d{2,3}|[A-Z]{1,3}\d{1,3})\s*[–\-—:]\s*\S',s): return True
    if re.match(r'^(CARGO|EMPREGO|FUN[ÇC][ÃA]O|[ÁA]REA|ESPECIALIDADE|N[ÍI]VEL|CONHECIMENTOS)\b',s,re.I) and len(s)<110: return True
    return False
for i in ids:
    L=open(f'{pasta}/{i}.txt',encoding='utf-8',errors='replace').read().split('\n')
    pos=[k for k,l in enumerate(L) if INI.search(l) and len(l.strip())<90]
    # último início que tem conteúdo depois (ignora sumário/menções)
    ini=None
    for k in pos:
        if len(L)-k>30: ini=k
    cand=[k for k in pos if re.search(r'ANEXO|^\s*\d*\.?\s*(DOS? )?(CONTE|OBJETOS)',L[k],re.I) ]
    if cand: ini=cand[-1] if len(L)-cand[-1]>30 else cand[0]
    print(f'=== {i} linhas {len(L)} inícios {pos[:8]} usado {ini}')
    if ini is None: continue
    hs=[(k,L[k].strip()) for k in range(ini,len(L)) if cab(L[k])]
    print(f'    cabeças {len(hs)}')
    for k,s in hs[:n]: print(f'    {k}: {s[:100]}')
