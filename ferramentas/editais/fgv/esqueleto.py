"""Gera, para cada edital da FGV, a lista de linhas candidatas a título (cargo, bloco, disciplina) no anexo de
conteúdo programático, com número da linha e o começo da linha seguinte. O Haiku rotula cada uma."""
import sys, re, os, json
sys.path.insert(0, '/home/claude/editais')
import regras_fgv as F
MAI = F.MAI

def linhas_secao(texto):
    sec = F.secao(texto)
    if sec is None: return None
    ls = [re.sub(r'^o\s+(?=[%s]{3})' % MAI, '', F.MARCA.sub('', x).strip()) for x in sec]   # marcador de lista lido como "o"
    rep = __import__('collections').Counter(x for x in ls if x and len(x) < 120)
    return ['' if (x and rep[x] >= 3 and (F.maiusculo(x) or 'EDITAL' in x.upper() or 'Página' in x)) else x for x in ls]

def candidata(l, seg, ant=''):
    if not l or re.fullmatch(r'\d{1,3}', l): return False
    m = re.match(r'^(?:\d{1,2}|[A-Z])[.)]\s*([%s][%s ,/\-–&()]{3,120})(?::|$)' % (MAI, MAI), l)
    if m and re.search(r'[%s]{4}' % MAI, m.group(1)): return True      # "1. DIREITO PENAL: 1.1 ...", "A) LEGISLAÇÃO"
    if re.match(r'^\d', l): return False
    # linha curta depois de linha vazia, começando com maiúscula: costuma ser título (cargo, área ou disciplina)
    if not ant and len(l) <= 160 and re.match(r'^[%s(]' % MAI, l) and not re.search(r'[,;]$', l): return True
    cab = re.split(r'[:.]\s', l, maxsplit=1)[0]
    if F.maiusculo(cab) and len(cab) >= 4 and len(cab) <= 160: return True
    if len(l) <= 90 and seg and re.match(r'^1\s*[.\-)]?\s', seg): return True
    return False

def esqueleto(i):
    t = open(f'/home/claude/editais/texto/{i}.txt', errors='replace').read()
    ls = linhas_secao(t)
    if ls is None: return None, None
    nao = [k for k, x in enumerate(ls) if x]
    prox = {nao[k]: (ls[nao[k + 1]] if k + 1 < len(nao) else '') for k in range(len(nao))}
    out = []
    for k, l in enumerate(ls):
        if l and candidata(l, prox.get(k, ''), ls[k - 1] if k else ''):
            out.append(f'{k:04d} | {l[:150]} || {prox.get(k, "")[:70]}')
    return ls, out

if __name__ == '__main__':
    for i in sys.argv[1:]:
        ls, out = esqueleto(i)
        if ls is None: print(i, 'sem anexo'); continue
        open(f'/home/claude/editais/fgv/esq/{i}.txt', 'w').write('\n'.join(out) + '\n')
        json.dump(ls, open(f'/home/claude/editais/fgv/esq/{i}.linhas.json', 'w'), ensure_ascii=False)
        print(i, len(ls), 'linhas na seção,', len(out), 'candidatas')
