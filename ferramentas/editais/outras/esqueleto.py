"""Gera, para cada edital da banca (BANCA), a lista de linhas candidatas a título (cargo, bloco, disciplina) no anexo de
conteúdo programático, com número da linha e o começo da linha seguinte. O Haiku rotula cada uma."""
import sys, re, os, json
BANCA = os.environ['BANCA']; R = f'/home/claude/editais/novas'
sys.path.insert(0, '/home/claude/editais')
import regras_fgv as F
MAI = F.MAI

INICIO = re.compile(r'^\s*(ANEXO\s+[IVX\d]+\s*[–\-:.]?\s*)?(D[OA]S?\s+)?(CONTE[ÚU]DOS?\s+PROGRAM[ÁA]TICOS?|PROGRAMAS?(\s+D[AE]S?\s+PROVAS?)?)\s*[:.]?\s*$', re.I)
ANEXO_CP = re.compile(r'^\s*ANEXO\s+([IVXl\d]+|[ÚU]NICO)\s*[–\-:.]?\s*.{0,40}?(CONTE[ÚU]DOS?(\s+PROGRAM[ÁA]TICOS?|\s+D[OA]S?\s+PROGRAMAS?)|PROGRAMAS?\s+D[AE]S?\s+PROVAS?|OBJETOS?\s+DE\s+AVALIA)', re.I)
ANEXO_CP_VELHO = re.compile(r'^\s*ANEXO\s+([IVX\d]+|[ÚU]NICO)\s*[–\-:.]?\s*(D[OA]S?\s+)?(CONTE[ÚU]DOS?\s+PROGRAM[ÁA]TICOS?|PROGRAMAS?\s+D[AE]S?\s+PROVAS?|OBJETOS?\s+DE\s+AVALIA)', re.I)
def secao(texto):
    linhas = texto.split('\n'); ini = None
    for i, l in enumerate(linhas):
        if INICIO.match(l.strip()) and len(l.strip()) < 90: ini = i
        elif re.search(r'\|\s*P[áa]gina\s+\d+\s+de\s+\d+\s*$', l): continue       # rodapé de página que repete o nome do anexo (AOCP)
        elif ANEXO_CP.match(l.strip()) and len(l.strip()) < 140: ini = i      # "ANEXO III – CONTEÚDOS PROGRAMÁTICOS (conforme ...)"
        # título com as letras espaçadas: "A N E X O I I – D O S C O N T E Ú D O S P R O G R A M Á T I C O S" (AOCP)
        elif re.fullmatch(r'(\S ){8,}\S', l.strip()) and re.match(r'ANEXO[IVX\d]+[–\-:.]?(D[OA]S?)?CONTE[ÚU]DOS?PROGRAM', l.replace(' ', ''), re.I): ini = i
        elif re.match(r'^\s*ANEXO\s+[IVXl\d]+\s*$', l) and any(re.search(r'CONTE[ÚU]DO|PROGRAM[ÁA]TIC', x, re.I) and len(x.strip()) < 140 for x in linhas[i+1:i+3]): ini = i + 1
        elif re.match(r'^\s*ANEXO\s+[IVX\d]+\s*$', l.strip()) and i + 1 < len(linhas) and INICIO.match(linhas[i+1].strip()): ini = i + 1
    numerado = None
    if ini is None:
        # Quadrix, Cebraspe e afins: item numerado do edital "18 DOS OBJETOS DE AVALIAÇÃO (HABILIDADES E CONHECIMENTOS)",
        # que termina no item seguinte ("19 DAS DISPOSIÇÕES FINAIS")
        for i, l in enumerate(linhas):
            m = re.match(r'^\s*(\d{1,2})\.?\s+D[OA]S?\s+(OBJETOS\s+DE\s+AVALIA|CONTE[ÚU]DOS?\s+PROGRAM)', l.strip())
            if m and len(l.strip()) < 120: ini, numerado = i, int(m.group(1))
    if ini is None:
        return F.secao(texto)
    if numerado is not None:
        fim = next((i for i in range(ini + 1, len(linhas)) if re.match(r'^\s*%d\.?\s+[%s]{3}' % (numerado + 1, MAI), linhas[i]) or F.FIM.match(linhas[i].strip())), len(linhas))
        return linhas[ini + 1:fim]
    # edital com mais de um anexo de conteúdo (magistratura: Anexo I e Anexo II): começa no primeiro título de anexo em
    # maiúsculas, solto, fora do índice (depois de 30% do texto), e segue pelos anexos de conteúdo seguintes
    eh_cp = lambda l: (INICIO.match(l) and len(l) < 90) or (ANEXO_CP.match(l) and len(l) < 140)
    # linha de índice ("15 ÍNDICE DE ANEXOS": ANEXO I ..., ANEXO II ... em linhas seguidas) não é o começo do anexo
    indice = lambda i: any(re.match(r'^\s*ANEXO\s+[IVX\d]+\s*[–\-:.]', x) and not eh_cp(x.strip()) for x in [y for y in linhas[i + 1:i + 4] if y.strip()][:1])
    reais = [i for i, l in enumerate(linhas) if eh_cp(l.strip()) and l.strip().upper() == l.strip() and not l.strip().endswith('.') and i > 0.3 * len(linhas) and not indice(i)]
    if reais and reais[0] < ini: ini = reais[0]
    fim = len(linhas)
    for i in range(ini + 1, len(linhas)):
        prox = [x.strip() for x in linhas[i + 1:i + 5] if x.strip()][:2]
        # "ANEXO II" seguido de "CONTEÚDO PROGRAMÁTICO" é cabeçalho de página (ou o anexo seguinte de conteúdo): não para
        if F.FIM.match(linhas[i].strip()) and not eh_cp(linhas[i].strip()) and not any(eh_cp(x) for x in prox): fim = i; break
    return linhas[ini + 1:fim]

# título de matéria no meio da linha, depois do fim do tópico anterior: "... Fiscal. DIREITO CIVIL: Conceito." ou
# "... Crédito Tributário. Finanças Municipais: receita" vira linha própria, para poder ser rotulado (09/12/2026)
MEIO_MAI = re.compile(r'(?<=[.;])\s+(?=[%s][%s ,]{5,80}:\s)' % (MAI, MAI))
MEIO_NOME = re.compile(r'(?<=[.;])\s+(?=([%s][^.;:]{3,60}):\s)' % MAI)
def dividir_titulos(ls):
    out = []
    for l in ls:
        if not l or len(l) < 40: out.append(l); continue
        cortes = {m.end() for m in MEIO_MAI.finditer(l) if m.start() > 15}
        for m in MEIO_NOME.finditer(l):
            if m.start() > 15 and any(F._n(m.group(1)).startswith(n) for n in F.NOMES_DISC): cortes.add(m.end())
        ini = 0
        for c in sorted(cortes):
            out.append(l[ini:c].rstrip()); ini = c
        out.append(l[ini:])
    return out

def linhas_secao(texto):
    sec = secao(texto)
    if sec is None: return None
    ls = [re.sub(r'^o\s+(?=[%s]{3})' % MAI, '', F.MARCA.sub('', x).strip()) for x in sec]   # marcador de lista lido como "o"
    ls = dividir_titulos(ls)
    rep = __import__('collections').Counter(x for x in ls if x and len(x) < 120)
    return ['' if (x and rep[x] >= 3 and (F.maiusculo(x) or 'EDITAL' in x.upper() or 'Página' in x)) else x for x in ls]

def candidata(l, seg, ant=''):
    if not l or re.fullmatch(r'\d{1,3}', l): return False
    m = re.match(r'^(?:\d{1,2}(?:\.\d{1,2}){0,4}|[A-Z])[.)]?\s*([%s][%s ,/\-–&()]{3,120})(?::|$)' % (MAI, MAI), l) if re.match(r'^(?:\d|[A-Z][.)])', l) else None
    if m and re.search(r'[%s]{4}' % MAI, m.group(1)): return True      # "1. DIREITO PENAL: 1.1 ...", "A) LEGISLAÇÃO"
    # "2. Noções de Direito" com "2.1. ..." na linha seguinte: título de matéria numerado em minúsculas (Polícia Civil SP)
    m = re.match(r'^(\d{1,2})\.?\s+([%s][^.;:]{2,80}?)\.?$' % MAI, l)
    if m and len(m.group(2).split()) <= 9 and re.match(r'^%s\.1\b' % m.group(1), seg or ''): return True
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
    # "Para o cargo de Escrevente:", "Cargos: Agente e Auxiliar", "Emprego – Analista" (Vunesp, em minúsculas)
    if len(l) <= 200 and re.match(r'^(?:(?:Para|Aos?)\s+(?:(?:os?|as?|todos\s+os)\s+)?)?(?:cargos?|empregos?|fun[çc][ãa]o|fun[çc][õo]es)\b\s*(?:de\b|[:–\-])', l, re.I): return True
    if BLOCO_FCC.match(l) and re.match(r'^[%s]{4}' % MAI, l): return True       # "CONHECIMENTOS GERAIS - Para os cargos ..."
    nome = re.sub(r'^\d{1,2}[.)]\s*', '', l).strip(' .:')
    if len(nome) <= 70 and re.match(r'^[%s]' % MAI, nome):
        if re.match(r'^(Grupo|Bloco|M[óo]dulo|Parte|Eixo)\s+[IVX\d]+\b', nome, re.I): return True      # "Grupo II"
        if any(F._n(nome).startswith(n) for n in F.NOMES_DISC): return True                       # "Direito Administrativo"
    m = re.match(r'^([%s][^:–.;]{2,70}?)\s[–-]\s+\S' % MAI, l)      # "Língua Portuguesa – Leitura e interpretação ..."
    if m and len(m.group(1).split()) <= 8 and any(F._n(m.group(1)).startswith(n) for n in F.NOMES_DISC): return True
    # "Língua Portuguesa: Ortografia ..." no começo da linha, depois de frase terminada
    m = re.match(r'^([%s][^:]{2,90}?):\s*\S' % MAI, l)
    if m and (not ant or re.search(r'[.;)]\s*$', ant) or F.maiusculo(ant) or any(F._n(m.group(1)).startswith(n) for n in F.NOMES_DISC)) and not re.search(r'\b(art|arts|Lei|nº|n\.)\s*$', m.group(1)) and len(m.group(1).split()) <= 12:
        return True
    return False

def esqueleto(i):
    t = open(f'{R}/texto/{BANCA}/{i}.txt', errors='replace').read()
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
        t = open(f'{R}/texto/{BANCA}/{i}.txt', errors='replace').read()
        tit = ' | '.join(x.strip() for x in t.split('\n') if x.strip())[:600]
        chave = ''
        cab = f'TÍTULO DO EDITAL: {tit}\nPASTA: {chave.split("/")[1] if "/" in chave else ""}'
        open(f'{R}/esq/{BANCA}/{i}.txt', 'w').write(cab + '\n' + '\n'.join(out) + '\n')
        json.dump(ls, open(f'{R}/esq/{BANCA}/{i}.linhas.json', 'w'), ensure_ascii=False)
        print(i, len(ls), 'linhas na seção,', len(out), 'candidatas')
