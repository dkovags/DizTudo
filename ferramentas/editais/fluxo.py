"""Ligação tópico -> assunto em duas passagens, com cache.
  D (disciplina): para rótulos que não são o nome exato de uma disciplina, e para tópicos que a passagem B devolveu com '-',
                  o Haiku aponta a disciplina de cada tópico.            chave: rótulo|tópico normalizado
  B (assunto):    por disciplina, o Haiku aponta os assuntos do tópico.  chave: disciplina|tópico normalizado
uso: python3 fluxo.py preparar [tamanho]   -> cria os lotes que já podem ser criados (d1/Dnnnn, b1/Bnnnn)
     python3 fluxo.py montar               -> grava final/<id>.json dos editais completos e mostra a cobertura
"""
import json,os,glob,collections,sys,re,unicodedata
B='/home/claude/editais/map/'
PD,PB=os.environ.get('PD','d1'),os.environ.get('PB','b1')   # pastas dos lotes D e B
LISTA=os.environ.get('LISTA','/home/claude/editais/limpos5.txt'); SAIDA=os.environ.get('SAIDA','/home/claude/editais/regras_out4'); FINAL=os.environ.get('FINAL','final')
D=json.load(open('/home/claude/classif/disciplinas.json'))
A=json.load(open('/home/claude/classif/assuntos.json'))
VAL=collections.defaultdict(set)
for d,c,*_ in A: VAL[d].add(c)
# Disciplinas vizinhas (09/12/2026): o lote B de uma disciplina leva também os assuntos das vizinhas, porque o rótulo do
# edital ("Noções de Informática", "Raciocínio Lógico") cobre matéria que a taxonomia guarda em outra disciplina.
VIZ={'inf':['sgi','red','cdi','gti','dev','bdd','gpu','eng','com'],'rlm':['mat','est','mfi'],'mat':['est','mfi','edu','rlm'],'grh':['agr'],'cpu':['fin'],
     'pcv':['con'],'bdd':['cdi','sgi','red'],'amb':['urb','eam','bio'],'ecv':['eam','eng','sgt','aqu'],'med':['mlg'],
     'adm':['con','fin','eti','gpu','eco','dec'],'civ':['emp','cdc','ntr','est2','eca','urb','dig'],'agr':['grh','gpu','fin','fmc','adm'],
     'por':['lin','art','edu'],'atu':['atr','pre'],'geo':['glg'],'glg':['geo','eam'],'atr':['est','pre']}
# Códigos que mudaram de disciplina (09/12/2026, pedido do Diego): respostas antigas são traduzidas na montagem
# eng04 de eam renumerado para eamn04; Geologia (glg) criada (09/12/2026, pedido do Diego)
MAPA={('eam','eng04'):('eam','eamn04'),('eam','eng04s01'):('eam','eamn04s01'),('eam','eng04s02'):('eam','eamn04s02'),('eam','eng04s03'):('eam','eamn04s03'),('eam','eng04s04'):('eam','eamn04s04'),('eam','eng04s05'):('eam','eamn04s05'),('est','est09'):('atr',None),('est','est09s01'):('atr','atr01s01'),('est','est09s02'):('atr','atr01s02'),
      ('est','est09s03'):('atr','atr02s01'),('est','est09s04'):('atr','atr02s02'),('est','est09s05'):('atr','atr02s03'),
      ('con','c17'):('dec',None),('con','c17s01'):('dec','dec01s01'),('con','c17s02'):('dec','dec02s01'),('con','c17s03'):('dec','dec02s02')}
def mapear(ch):
    r=[]
    for x in ch:
        y=list(MAPA.get(tuple(x),x))
        if y not in r: r.append(y)
    return r
def norm(t):
    t=unicodedata.normalize('NFKC',t).lower()
    return re.sub(r'\s+',' ',t).strip(' .;:,')
def chave_nome(t):
    t=''.join(c for c in unicodedata.normalize('NFD',t.lower()) if unicodedata.category(c)!='Mn')
    t=re.sub(r'[^a-z0-9 ]',' ',t); t=re.sub(r'\s+',' ',t).strip()
    return re.sub(r'^(nocoes( basicas)? de |conhecimentos( basicos)? de |fundamentos de |topicos de )','',t)
EXATO={}
for c,v in D.items():
    EXATO.setdefault(chave_nome(v['nome']),c)   # só o nome da disciplina; apelido vai para a passagem D
def disc_exata(rotulo): return EXATO.get(chave_nome(rotulo))
def editais(): return open(LISTA).read().split()
def estrutura(i): return json.load(open(f'{SAIDA}/{i}.json'))
def conteudos(s): return s['comuns']+[x for c in s['cargos'] for x in c['disciplinas']]

def ler_out(arq, itens, modo, ds=None):
    """devolve (respostas, erros). modo D: um código de disciplina ou '-'; modo B: até 3 códigos de assunto, a disciplina, ou '-'"""
    try: linhas=[x.strip() for x in open(arq,encoding='utf-8') if x.strip()]
    except FileNotFoundError: return None,['falta '+arq]
    er=[]; resp=[]
    if len(linhas)!=len(itens): er.append(f'esperadas {len(itens)} linhas, vieram {len(linhas)}')
    for k,x in enumerate(linhas,1):
        m=re.fullmatch(r'(\d{3}) (-|[a-z0-9:.]+(?:,[a-z0-9:.]+){0,2})',x)
        if not m: er.append(f'linha {k} fora do formato: {x[:70]}'); continue
        if int(m.group(1))!=k: er.append(f'linha {k}: número {m.group(1)} fora de ordem'); continue
        cs=[] if m.group(2)=='-' else m.group(2).split(',')
        if modo=='D':
            if len(cs)>1 or (cs and cs[0] not in D): er.append(f'linha {k}: escreva um código de disciplina de disciplinas.txt ou -')
            resp.append(cs[0] if cs else None); continue
        ch=[]
        for c in cs:
            if c in ds: ch.append([c,None]); continue
            if ':' in c:
                d,a=c.split(':',1)
                if d in ds and a in VAL[d]: ch.append([d,a])
                else: er.append(f'linha {k}: {c} não existe nos arquivos deste lote')
                continue
            onde=[d for d in ds if c in VAL[d]]
            if len(onde)==1: ch.append([onde[0],c])
            elif not onde: er.append(f'linha {k}: código {c} não existe nos arquivos deste lote')
            else: er.append(f'linha {k}: código {c} existe em {onde}; escreva disciplina:código')
        resp.append(ch)
    return resp,er

def estado():
    """lê tudo o que já foi respondido e o que já está em lote"""
    rd={}; rb={}; emd=set(); emb=set()
    for f in sorted(glob.glob(B+PD+'/D*.json')):
        j=json.load(open(f)); r,er=ler_out(f[:-5]+'.out',j['itens'],'D')
        for it in j['itens']: emd.add(it[0])
        if r is not None and not er:
            for it,x in zip(j['itens'],r): rd[it[0]]=x
    for pasta in ('lotes',PB):
        for f in sorted(glob.glob(B+pasta+'/B*.json')):
            j=json.load(open(f)); ds=j['grupo'].split(',')
            if len(ds)!=1: continue                      # lotes antigos de várias disciplinas não entram
            r,er=ler_out(f[:-5]+'.out',j['itens'],'B',j.get('ds') or ds)   # lote mais novo vale sobre o mais antigo
            if pasta==PB:
                for it in j['itens']: emb.add(ds[0]+'|'+it[1])
            if r is not None and not er:
                for it,x in zip(j['itens'],r):
                    if pasta=='lotes' and disc_exata(it[2])!=ds[0]: continue   # do piloto só vale o rótulo de nome exato
                    rb[ds[0]+'|'+it[1]]=x
    return rd,rb,emd,emb

def percorrer():
    """(rótulo, texto, disciplina exata ou None) de todos os tópicos, sem repetir (rótulo, texto)"""
    visto=set()
    for i in editais():
        for d in conteudos(estrutura(i)):
            r=d['nome'].strip()[:300]; ex=disc_exata(r)
            for t in d['topicos']:
                t=t.strip()[:300]
                if (r,t) in visto: continue
                visto.add((r,t)); yield r,t,ex

def gravar_b(nome,g,parte):
    ds=[g]+[v for v in VIZ.get(g,[]) if v in VAL]
    with open(B+PB+f'/{nome}.txt','w') as f:
        f.write('DISCIPLINAS: '+' '.join(ds)+'\nARQUIVOS: '+' '.join(f'{B}tax/{d}.txt' for d in ds)+'\n'); ult=None
        for k,(n,(r,t)) in enumerate(parte,1):
            if r!=ult: f.write(f'## {r}\n'); ult=r
            f.write(f'{k:03d} {t}\n')
    json.dump({'grupo':g,'ds':ds,'itens':[[g,n,r,t] for n,(r,t) in parte]},open(B+PB+f'/{nome}.json','w'),ensure_ascii=False)

def reabrir(T):
    """novos lotes B para o que foi respondido só com o código da disciplina, quando a disciplina tem vizinhas que o lote
    anterior ainda não levava"""
    rd,rb,emd,emb=estado(); por=collections.defaultdict(collections.OrderedDict); visto=collections.defaultdict(set); item={}
    for pasta in ('lotes',PB):
        for f in sorted(glob.glob(B+pasta+'/B*.json')):
            j=json.load(open(f)); g=j['grupo']
            if g not in VIZ: continue
            for _,n,r,t in j['itens']:
                visto[g+'|'+n]|=set(j.get('ds') or [g]); item[g+'|'+n]=(g,n,r,t)
    for k,(g,n,r,t) in item.items():
        forcar=g in os.environ.get('FORCAR','').split(',')   # disciplina que ganhou assuntos novos: reabre mesmo já vista
        if (rb.get(k)==[[g,None]] or (forcar and rb.get(k)==[])) and (forcar or not set([g]+[v for v in VIZ[g] if v in VAL])<=visto[k]): por[g].setdefault(n,(r,t))
    px=1+max([int(os.path.basename(f)[1:5]) for f in glob.glob(B+PB+'/B*.json')] or [0]); nb=0
    for g in sorted(por,key=lambda g:-len(por[g])):
        lista=sorted(por[g].items(),key=lambda x:x[1][0])
        for i in range(0,len(lista),T):
            gravar_b(f'B{px:04d}',g,lista[i:i+T]); px+=1; nb+=1
    print('reabertos:',{g:len(v) for g,v in por.items()},'lotes',nb)

def preparar(T):
    rd,rb,emd,emb=estado()
    paraD=collections.OrderedDict(); paraB=collections.defaultdict(collections.OrderedDict)
    for r,t,ex in percorrer():
        n=norm(t); kd=r+'|'+n
        if ex and ex in VAL:
            kb=ex+'|'+n
            if kb in rb:
                if rb[kb]==[] and kd not in rd and kd not in emd: paraD[kd]=(r,t)      # '-' na B: vai para a D
                elif rb[kb]==[] and rd.get(kd) and rd[kd]!=ex and rd[kd] in VAL and rd[kd]+'|'+n not in rb and rd[kd]+'|'+n not in emb: paraB[rd[kd]].setdefault(n,(r,t))
            elif kb not in emb: paraB[ex].setdefault(n,(r,t))
        else:
            if kd in rd:
                d=rd[kd]
                if d and d in VAL and d+'|'+n not in rb and d+'|'+n not in emb: paraB[d].setdefault(n,(r,t))
            elif kd not in emd: paraD[kd]=(r,t)
    os.makedirs(B+PD,exist_ok=True); os.makedirs(B+PB,exist_ok=True)
    px=1+max([int(os.path.basename(f)[1:5]) for f in glob.glob(B+PD+'/D*.json')] or [0]); nd=0
    lista=list(paraD.items())
    for i in range(0,len(lista),T):
        parte=lista[i:i+T]; nome=f'D{px:04d}'; px+=1; nd+=1
        with open(B+PD+f'/{nome}.txt','w') as f:
            ult=None
            for k,(kd,(r,t)) in enumerate(parte,1):
                if r!=ult: f.write(f'## {r}\n'); ult=r
                f.write(f'{k:03d} {t}\n')
        json.dump({'itens':[[kd,r,t] for kd,(r,t) in parte]},open(B+PD+f'/{nome}.json','w'),ensure_ascii=False)
    px=1+max([int(os.path.basename(f)[1:5]) for f in glob.glob(B+PB+'/B*.json')] or [0]); nb=0; ib=0
    for g in sorted(paraB,key=lambda g:(-len(paraB[g]),g)):
        lista=sorted(paraB[g].items(),key=lambda x:x[1][0])
        if len(lista)%T and len(lista)%T<25 and len(lista)>T: pass
        for i in range(0,len(lista),T):
            parte=lista[i:i+T]; nome=f'B{px:04d}'; px+=1; nb+=1; ib+=len(parte)
            gravar_b(nome,g,parte)
    print(f'respostas: D {len(rd)}, B {len(rb)} | lotes novos: D {nd} ({len(paraD)} itens), B {nb} ({ib} itens)')

def montar():
    rd,rb,emd,emb=estado(); os.makedirs(B+FINAL,exist_ok=True)
    tot=collections.Counter(); prontos=[]
    for i in editais():
        s=estrutura(i); falta=0
        for d in conteudos(s):
            r=d['nome'].strip()[:300]; ex=disc_exata(r); novo=[]; usados=collections.Counter()
            for t in d['topicos']:
                t=t.strip()[:300]; n=norm(t); tot['topicos']+=1; ch=None
                if ex and ex in VAL and rb.get(ex+'|'+n): ch=rb[ex+'|'+n]
                elif ex and ex in VAL and ex+'|'+n not in rb: falta+=1
                else:
                    kd=r+'|'+n
                    if kd not in rd: falta+=1
                    else:
                        dd=rd[kd]
                        if dd is None: ch=[]
                        elif dd not in VAL: ch=[[dd,None]]
                        elif dd+'|'+n in rb: ch=rb[dd+'|'+n] or [[dd,None]]
                        else: falta+=1
                if ch: ch=mapear(ch)
                if ch:
                    tot['ligados']+=1; tot['so_disciplina']+= all(a is None for _,a in ch)
                    for a,_ in ch: usados[a]+=1
                    novo.append({'texto':t,'assuntos':[{'disciplina':a,'assunto':b} for a,b in ch]})
                else:
                    if ch==[]:
                        tot['sem_ligacao']+=1
                        if os.environ.get('DESCARTAR_SEM'): continue   # resto de texto, bibliografia, cabeçalho: fora
                    novo.append(t)
            d['topicos']=novo
            mais=usados.most_common(1)
            d['disciplina']=ex or (mais[0][0] if mais and mais[0][1]>=0.5*max(1,len(novo)) else '')
        tot['faltando']+=falta
        s['comuns']=[d for d in s['comuns'] if d['topicos']]
        for c in s['cargos']: c['disciplinas']=[d for d in c['disciplinas'] if d['topicos']]
        s['cargos']=[c for c in s['cargos'] if c['disciplinas'] or s['comuns']]
        if falta==0:
            json.dump(s,open(B+FINAL+f'/{i}.json','w'),ensure_ascii=False,separators=(',',':')); prontos.append(i)
    open(B+'prontos.txt','w').write('\n'.join(prontos))
    print('editais completos',len(prontos),'de',len(editais()),dict(tot))

if __name__=='__main__':
    if sys.argv[1]=='preparar': preparar(int(sys.argv[2]) if len(sys.argv)>2 else 140)
    elif sys.argv[1]=='montar': montar()
    elif sys.argv[1]=='reabrir': reabrir(int(sys.argv[2]) if len(sys.argv)>2 else 120)
    elif sys.argv[1]=='validar':
        l=sys.argv[2]; pasta=PD if l[0]=='D' else PB; j=json.load(open(B+f'{pasta}/{l}.json'))
        r,er=ler_out(B+f'{pasta}/{l}.out',j['itens'],l[0],j.get('ds') or j.get('grupo','').split(','))
        if er: print('ERRO:\n  '+'\n  '.join(er[:30])); sys.exit(1)
        print('OK',len(r),'itens;',sum(1 for x in r if not x),'com -')
