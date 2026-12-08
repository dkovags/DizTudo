"""Mede o leitor por regras numa pasta de textos de edital: limpo (sem aviso e sem suspeita), suspeito, com avisos, não lido.
As suspeitas são conferências do resultado (título quebrado, tópico em maiúsculas, numeração não dividida)."""
import json,glob,re,collections,sys,os,time
sys.path.insert(0,os.path.dirname(os.path.abspath(__file__)))
import regras_cebraspe as R
def suspeitos(j):
    k=collections.Counter(); ex=[]
    def chk(d):
        n=d['nome']; ts=d['topicos']
        def m(c,s):
            k[c]+=1
            if len(ex)<3: ex.append(c+': '+s[:80])
        if n.count('(')!=n.count(')'): m('parenteses',n)
        if len(n)>120: m('nome_longo',n)
        if len(n)<3: m('nome_curto',n)
        if not ts: m('sem_topicos',n)
        if len(ts)==1 and len(ts[0])<60 and ts[0].upper()==ts[0]: m('um_topico_curto',n+' => '+ts[0])
        for t in ts:
            if len(t)>12 and t.upper()==t and len(re.findall(r'[A-ZÀ-Þ]{5,}',t))>=2 and re.search(r'[A-ZÀ-Þ]{7,}',t) and not re.search(r'\d',t): m('topico_maiusculo',n+' => '+t); break
        if re.search(r'\b(EXCETO|SOMENTE|APENAS)\b',n): m('escopo_no_nome',n)
        for t in ts:
            if len(re.findall(r'[.;] \d{1,2}(?:\.\d{1,2})* [A-ZÀ-Þ]',t))>=2: m('numeracao_colada',n+' => '+t[:60]); break
    hif=sum(len(re.findall(r'[a-zà-ÿ]- [a-zà-ÿ]',t)) for d in j.get('comuns',[])+[x for c in j['cargos'] for x in c.get('disciplinas',[])] for t in d['topicos'])
    if hif>=8: k['hifenizado']+=1
    for d in j.get('comuns',[]): chk(d)
    for c in j['cargos']:
        if len(c['cargo'])>300 or len(c['cargo'])<3: k['cargo_nome']+=1
        if not c.get('disciplinas') and not j.get('comuns'): k['cargo_vazio']+=1
        for d in c.get('disciplinas',[]): chk(d)
    return k,ex
if __name__=='__main__':
    # uso: python3 medir.py <pasta com os textos dos editais (id.txt)> [pasta de saída das estruturas limpas]
    pasta=sys.argv[1]; saida=sys.argv[2] if len(sys.argv)>2 else None
    ids=sorted(f[:-4] for f in os.listdir(pasta) if f.endswith('.txt'))
    t0=time.time(); tot=collections.Counter(); sus=collections.Counter(); exs=collections.defaultdict(list)
    for i in ids:
        s,av=R.ler(open(os.path.join(pasta,i+'.txt'),encoding='utf-8',errors='replace').read())
        if s is None: tot['nao_lido']+=1; continue
        k,ex=suspeitos(s)
        if av: tot['com_avisos']+=1; continue
        if k:
            tot['suspeito']+=1
            for c in k: sus[c]+=1; exs[c].append((i,[e for e in ex if e.startswith(c)][:1]))
            continue
        tot['limpo']+=1
        if saida: json.dump(s,open(os.path.join(saida,i+'.json'),'w'),ensure_ascii=False,separators=(',',':'))
    print(len(ids),dict(tot),round(time.time()-t0,1),'s')
    for c,v in sus.most_common(): print(c,v,exs[c][:5])
