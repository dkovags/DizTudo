"""uso: BANCA=<banca> FINAL=<pasta final em map/> python3 conferir_final.py – confere as estruturas já ligadas à taxonomia.
Segura o edital em que (a) uma disciplina de nome conhecido tem a maioria dos tópicos ligada a outra matéria (conteúdo de
outro bloco caiu dentro dela) ou (b) boa parte dos tópicos foi descartada por não ser conteúdo. Grava finais_ok.txt e
finais_retidos.txt em esq/<BANCA>/."""
import sys, os, json, glob, collections
sys.path.insert(0, '/home/claude/editais/map')
os.environ.setdefault('LISTA', '/dev/null')
import fluxo as F
BANCA = os.environ['BANCA']; FINAL = '/home/claude/editais/map/' + os.environ['FINAL'] + '/'
SAIDA = f'/home/claude/editais/novas/saida/{BANCA}/'; E = f'/home/claude/editais/novas/esq/{BANCA}/'

import re
# referência bibliográfica (autor, cidade: editora, ano), que a ligação descarta de propósito
BIB = re.compile(r'^[A-ZÀ-Ú][A-ZÀ-Ú\-\' ]+,\s*[A-ZÀ-Ú]|\b(?:Editora|Ed\.|Dispon[íi]vel em|http|[Vv]ol\.?\s*\d|\d+\.?\s*ed\b)|:\s*[A-ZÀ-Ú][\w ]+,\s*(?:19|20)\d\d|^[^,]{2,40},\s*(?:19|20)\d\d\.?$')
MIST_N, MIST_P = int(os.environ.get('MIST_N', 12)), float(os.environ.get('MIST_P', 0.25))
MANUAL = set(open(E + 'retidos_manual.txt').read().split()) if os.path.exists(E + 'retidos_manual.txt') else set()

def conferir(i):
    s = json.load(open(FINAL + f'{i}.json')); m = []
    ant = json.load(open(SAIDA + f'{i}.json'))
    # tópicos descartados na ligação, sem contar a bibliografia (a referência e as duas linhas de cada lado dela)
    ficou = {(t if isinstance(t, str) else t['texto']) for d in F.conteudos(s) for t in d['topicos']}
    n0 = n1 = 0
    for d in F.conteudos(ant):
        ts = [t.strip()[:300] for t in d['topicos']]; bib = [bool(BIB.search(t)) for t in ts]
        for k, t in enumerate(ts):
            if any(bib[max(0, k - 2):k + 3]): continue
            n0 += 1; n1 += t in ficou
    if n1 < 0.8 * n0: m.append(f'{round(100 * (1 - n1 / max(1, n0)))}% dos tópicos descartados (fora bibliografia)')
    for c in s['cargos']:       # conteúdo sem título de matéria, muito misturado: pode ser de vários cargos
        for d in c['disciplinas']:
            if not d['nome'].startswith('Conhecimentos') or len(d['topicos']) < 80: continue
            ds = collections.Counter(t['assuntos'][0]['disciplina'] for t in d['topicos'] if isinstance(t, dict) and t['assuntos'])
            if len(ds) >= MIST_N and ds.most_common(1)[0][1] < MIST_P * sum(ds.values()): m.append(f'{c["cargo"][:40]}: conteúdo específico espalhado por {len(ds)} matérias'); break
        else: continue
        break
    if len(s['cargos']) < len(ant['cargos']): m.append('cargo ficou sem conteúdo depois da ligação')
    for d in F.conteudos(s):
        ex = F.disc_exata(d['nome'])
        if not ex or len(d['topicos']) < 6: continue
        perto = {ex, *F.VIZ.get(ex, [])} | {k for k, v in F.VIZ.items() if ex in v}
        fora = sum(1 for t in d['topicos'] if isinstance(t, dict) and t['assuntos'] and all(a['disciplina'] not in perto for a in t['assuntos']))
        if fora > 0.5 * len(d['topicos']): m.append(f'"{d["nome"][:40]}": {fora} de {len(d["topicos"])} tópicos são de outra matéria'); break
    return m

if __name__ == '__main__':
    ok, ret = [], []; AP = set(open(E + 'aprovados.txt').read().split())
    for f in sorted(glob.glob(FINAL + '*.json')):
        i = os.path.basename(f)[:-5]
        if not os.path.exists(SAIDA + f'{i}.json') or i not in AP: continue      # só o que passou na primeira conferência
        m = conferir(i) + (['retido na leitura do relatório de rotulagem'] if i in MANUAL else [])
        (ret.append(f'{i}\t' + '; '.join(m)) if m else ok.append(i))
    open(E + 'finais_ok.txt', 'w').write(''.join(x + '\n' for x in ok)); open(E + 'finais_retidos.txt', 'w').write(''.join(x + '\n' for x in ret))
    print('ok', len(ok), 'retidos', len(ret)); print('\n'.join(ret[:40]))
