"""uso: python3 classificar.py – reclassifica os editais FGV ainda não carregados (fgv/pendentes.json) e lista os limpos novos em fgv/limpos_novos.txt"""
import json,sys,importlib.util
sys.path.insert(0,'/home/claude/editais')
from medir import suspeitos
spec=importlib.util.spec_from_file_location('fl','/home/claude/editais/map/fluxo.py'); fl=importlib.util.module_from_spec(spec); a=sys.argv; sys.argv=['x']; spec.loader.exec_module(fl); sys.argv=a
B='/home/claude/editais/fgv/'
res=json.load(open(B+'pendentes.json'))
excl=set()
for f in ['retidos.txt','carregados.txt','lista3.txt']:
    try: excl|=set(open(B+f).read().split())
    except FileNotFoundError: pass
ok=[];mot={}
for i in res:
    if i in excl: continue
    try: j=json.load(open(f'{B}saida/{i}.json'))
    except FileNotFoundError: continue
    k,_=suspeitos(j); k.pop('topico_maiusculo',None)
    ds=[d for c in j['cargos'] for d in c.get('disciplinas',[])]+j.get('comuns',[])
    if len({d['nome'] for d in ds})<2: k['poucas_disc']+=1
    if any(len(d['topicos'])>150 and (len(d['topicos'])>400 or fl.chave_nome(d['nome']) not in fl.EXATO) for d in ds): k['disc_grande']+=1
    res[i]=list(k)
    if not k: ok.append(i)
    for x in k: mot[x]=mot.get(x,0)+1
json.dump(res,open(B+'pendentes.json','w'))
open(B+'limpos_novos.txt','w').write('\n'.join(ok)+'\n')
print(len(ok),'limpos', mot)
