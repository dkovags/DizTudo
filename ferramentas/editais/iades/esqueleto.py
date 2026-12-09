"""Gera, para cada edital do Iades, a lista de linhas candidatas a título (cargo, bloco, disciplina) no anexo de
conteúdo programático, com número da linha e o começo da linha seguinte. O Haiku rotula cada uma."""
import sys, re, os, json
sys.path.insert(0, '/home/claude/editais')
import regras_fgv as F
MAI = F.MAI

INICIO = re.compile(r'^\s*(ANEXO\s+[IVX\d]+\s*[–\-:.]?\s*)?(D[OA]S?\s+)?(CONTE[ÚU]DOS?\s+PROGRAM[ÁA]TICOS?|PROGRAMAS?(\s+D[AE]S?\s+PROVAS?)?)\s*[:.]?\s*$', re.I)
def secao(texto):
    linhas = texto.split('\n'); ini = None
    for i, l in enumerate(linhas):
        if INICIO.match(l.strip()) and len(l.strip()) < 90: ini = i
        elif re.match(r'^\s*ANEXO\s+[IVX\d]+\s*$', l.strip()) and i + 1 < len(linhas) and INICIO.match(linhas[i+1].strip()): ini = i + 1
    if ini is None:
        return F.secao(texto)
    fim = len(linhas)
    for i in range(ini + 1, len(linhas)):
        if F.FIM.match(linhas[i].strip()): fim = i; break
    return linhas[ini + 1:fim]

def linhas_secao(texto):
    sec = secao(texto)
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

BLOCO_FCC = re.compile(r'^(CONHECIMENTOS|CARGOS?\b|PARA\s+O|PARA\s+OS|[ÁA]REA|ESPECIALIDADE|N[ÍI]VEL|BLOCO|M[ÓO]DULO|GRUPO|PROVA|ANALISTA|T[ÉE]CNICO|AUXILIAR|AGENTE|ASSISTENTE|OFICIAL|JUIZ|PROCURADOR|DEFENSOR|AUDITOR)\b')
def candidata_fcc(l, seg, ant=''):
    if candidata(l, seg, ant): return True
    if BLOCO_FCC.match(l) and re.match(r'^[%s]{4}' % MAI, l): return True       # "CONHECIMENTOS GERAIS - Para os cargos ..."
    nome = re.sub(r'^\d{1,2}[.)]\s*', '', l).strip(' .:')
    if len(nome) <= 70 and re.match(r'^[%s]' % MAI, nome):
        if re.match(r'^(Grupo|Bloco|M[óo]dulo|Parte|Eixo)\s+[IVX\d]+\b', nome, re.I): return True      # "Grupo II"
        if any(F._n(nome).startswith(n) for n in F.NOMES_DISC): return True                       # "Direito Administrativo"
    # "Língua Portuguesa: Ortografia ..." no começo da linha, depois de frase terminada
    m = re.match(r'^([%s][^:]{2,90}?):\s*\S' % MAI, l)
    if m and (not ant or re.search(r'[.;)]\s*$', ant) or F.maiusculo(ant) or any(F._n(m.group(1)).startswith(n) for n in F.NOMES_DISC)) and not re.search(r'\b(art|arts|Lei|nº|n\.)\s*$', m.group(1)) and len(m.group(1).split()) <= 12:
        return True
    return False

def esqueleto(i):
    t = open(f'/home/claude/editais/iades/texto/{i}.txt', errors='replace').read()
    ls = linhas_secao(t)
    if ls is None: return None, None
    nao = [k for k, x in enumerate(ls) if x]
    prox = {nao[k]: (ls[nao[k + 1]] if k + 1 < len(nao) else '') for k in range(len(nao))}
    out = []
    for k, l in enumerate(ls):
        if l and candidata_fcc(l, prox.get(k, ''), ls[k - 1] if k else ''):
            out.append(f'{k:04d} | {l[:150]} || {prox.get(k, "")[:70]}')
    return ls, out

if __name__ == '__main__':
    for i in sys.argv[1:]:
        ls, out = esqueleto(i)
        if ls is None: print(i, 'sem anexo'); continue
        t = open(f'/home/claude/editais/iades/texto/{i}.txt', errors='replace').read()
        tit = ' | '.join(x.strip() for x in t.split('\n') if x.strip())[:600]
        chave = {l.split('\t')[0]: l.split('\t')[1].strip() for l in open('/home/claude/editais/iades/chaves_raw.txt')}.get(i, '')
        cab = f'TÍTULO DO EDITAL: {tit}\nPASTA: {chave.split("/")[1] if "/" in chave else ""}'
        open(f'/home/claude/editais/iades/esq/{i}.txt', 'w').write(cab + '\n' + '\n'.join(out) + '\n')
        json.dump(ls, open(f'/home/claude/editais/iades/esq/{i}.linhas.json', 'w'), ensure_ascii=False)
        print(i, len(ls), 'linhas na seção,', len(out), 'candidatas')
