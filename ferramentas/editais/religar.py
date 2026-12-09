"""Religa, nas estruturas já enviadas (lotes/*.json.gz), os tópicos que estavam só na disciplina e ganharam assunto na
reabertura (fluxo.py reabrir). Grava lotes novos só com os editais que mudaram.
uso: python3 religar.py <ordem.tsv: objeto<TAB>banca, do mais antigo para o mais novo> <sufixo> [max por lote]"""
import sys,json,gzip,hashlib,collections,os
sys.path.insert(0,'/home/claude/editais/map'); sys.argv_=sys.argv; 
import importlib.util
sp=importlib.util.spec_from_file_location('fluxo','/home/claude/editais/map/fluxo.py'); F=importlib.util.module_from_spec(sp); sp.loader.exec_module(F)
rd,rb,emd,emb=F.estado()
ordem=[l.split('\t') for l in open(sys.argv[1]).read().split('\n') if l.strip()]; suf=sys.argv[2]; MAX=int(sys.argv[3]) if len(sys.argv)>3 else 60
atual={}; banca={}
for obj,b in ordem:
    arq='/home/claude/editais/lotes/'+os.path.basename(obj)
    if not os.path.exists(arq): print('falta local:',arq); continue
    for i,e in json.load(gzip.open(arq)).items(): atual[i]=e; banca[i]=b
tot=collections.Counter(); mud=collections.defaultdict(dict)
for i,e in atual.items():
    mudou=False
    for d in e.get('comuns',[])+[x for c in e.get('cargos',[]) for x in c.get('disciplinas',[])]:
        for t in d.get('topicos',[]):
            if not isinstance(t,dict): continue
            ls=t.get('assuntos') or []
            m=[{'disciplina':a,'assunto':b} for a,b in F.mapear([[l['disciplina'],l['assunto']] for l in ls])]
            if m!=ls: t['assuntos']=ls=m; mudou=True; tot['mapeados']+=1
            tot['topicos']+=1
            if not ls or any(l['assunto'] is not None for l in ls): continue
            tot['so_disciplina']+=1
            g=ls[0]['disciplina']
            if g not in F.VIZ: continue
            tot['reabriveis']+=1
            novo=rb.get(g+'|'+F.norm(t['texto']))
            if not novo or novo==[[g,None]]: continue
            t['assuntos']=[{'disciplina':a,'assunto':b} for a,b in novo]; mudou=True; tot['religados']+=1
            tot['para_vizinha']+= any(a!=g for a,_ in novo)
    if mudou: mud[banca[i]][i]=e
print(dict(tot)); os.makedirs('saida',exist_ok=True); reg=[]
for b,ed in mud.items():
    ids=sorted(ed,key=int)
    for k in range(0,len(ids),MAX):
        parte={i:ed[i] for i in ids[k:k+MAX]}
        corpo=gzip.compress(json.dumps(parte,ensure_ascii=False).encode(),mtime=0)
        nome=f'{b}_{suf}_{k//MAX+1:02d}.json.gz'; open('saida/'+nome,'wb').write(corpo)
        reg.append((nome,b,len(parte),len(corpo),hashlib.sha256(corpo).hexdigest()))
json.dump(reg,open('saida/registro.json','w'))
for r in reg: print(*r[:4])
