"""uso: analisar.py <ID>... | --alvo – editais do Iades pelo estilo da banca, sem rotulador.
Lê texto/<ID>.txt, acha o anexo do conteúdo programático, abre cada cargo pelo código de três dígitos
("201 – TÉCNICO…", "A) ADMINISTRADOR (CÓDIGO 101)", "2.1 ADVOGADO (Código 100)") e grava saida2/<ID>.json no
formato do montador, com um relatório de conferência em saida2/<ID>.rel.json."""
import sys, re, json, os, collections
sys.path.insert(0, '/home/claude/editais')
import regras_cebraspe as R
P = '/home/claude/editais/iades/'
MAI = R.MAI
INI = re.compile(r'CONTE[ÚU]DOS? PROGRAM[ÁA]TICOS?|OBJETOS? DE AVALIA[ÇC][ÃA]O', re.I)
PREF = r'(?:(?:[\dIVX]+(?:\.\d+)*\.?|\(?[A-Za-z]\)|[A-Z](?:\.\d+)+\.?)\s+)?'
A1 = re.compile(r'^\s*' + PREF + r'(?P<n>[^\d(][^()]{2,130}?(?:\([^()\d]{2,40}\))?)\s*\(\s*c[óo]d(?:igo|\.)?\s*:?\s*(?P<c>\d{3})\s*\)\s*[.:]?\s*(?P<r>.*)$', re.I)
A2 = re.compile(r'^\s*(?P<c>\d{3})\s*(?:[–\-—:]\s*|\s+)(?P<n>[%s][^\d]{3,130}?)(?:[.:]\s+(?P<r>\d.*|[%s].*)|[.:]?\s*)$' % (MAI, MAI))
A3 = re.compile(r'^\s*' + PREF + r'CONHECIMENTOS\s+ESPEC[ÍI]FICOS\b.*[–\-—]\s*(?P<n>[^()–\-—]{3,100}?)\s*\((?P<c>\d{3})\)\s*[.:]?\s*(?P<r>)$', re.I)
A4 = re.compile(r'^\s*\d+\.\d+\.?\s+(?P<n>[%s][^()\d.]{3,100}?)\s*\((?P<c>\d{3})\)\s*[.:]?\s*(?P<r>.*)$' % MAI)
BL = re.compile(r'^\s*(?:[IVX]+\s*[-–.]\s*|\d+(?:\.\d+)*\s*[-–.]*\s*|[A-Z]\s+|\([A-Z]\)\s*)?(?P<h>(?:CONHECIMENTOS?|CONTE[ÚU]DOS?|[ÁA]REA\s+DE\s+CONHECIMENTOS?)\s+(?:EM\s+)?(?P<t>B[ÁA]SIC[OA]S?|GERAIS|GERAL|COMUNS?|ESPEC[ÍI]FIC[IO]*S?|COMPLEMENTARES)\b[^:]{0,170})(?::\s*(?P<r>.*))?$', re.I)
NIV = re.compile(r'N[ÍI]VEL\s+(?:DE\s+)?(FUNDAMENTAL|M[ÉE]DIO|SUPERIOR|T[ÉE]CNICO)', re.I)

def maiusc(s):
    let = [c for c in s if c.isalpha()]
    return len(let) >= 4 and sum(1 for c in let if c.isupper()) / len(let) > 0.85

def secao(L):
    pos = [k for k, l in enumerate(L) if INI.search(l) and len(l.strip()) < 110]
    cand = [k for k in pos if re.match(r'\s*ANEXO\b', L[k], re.I)] or [k for k in pos if re.search(r'ANEXO', L[k], re.I)] or [k for k in pos if re.match(r'\s*(\d+\.?\s*)?(DOS? )?(CONTE|OBJETOS)', L[k], re.I)]
    cand = [k for k in cand if len(L) - k > 25]
    best = None
    for k in cand:
        f = len(L)
        for j in range(k + 3, len(L)):
            if re.match(r'\s*ANEXO\s+[IVX\d]+\b', L[j]) and not INI.search(L[j]): f = j; break
        if best is None or f - k > best[1] - best[0]: best = (k, f)
    return best

def limpar(L, a, f):
    """Tira do anexo o que é da página (cabeçalho repetido do edital, numeração) e as linhas vazias."""
    freq = collections.Counter(l.strip() for l in L if l.strip())
    norm = lambda x: re.sub(r'\d+', '#', x)
    freqn = collections.Counter(norm(l.strip()) for l in L if l.strip())
    ORG = r'CONCURSO|CADASTRO|EDITAL|PROVIMENTO|GOVERNO|SECRETARIA|MINIST[ÉE]RIO|EMPRESA|COMPANHIA|CONSELHO|FUNDA[ÇC][ÃA]O|INSTITUTO|NORMATIVO|P[ÚU]BLICOS?\s*$|ISSN'
    S = []
    for l in L[a + 1:f]:
        s = l.strip()
        if not s: continue
        if re.fullmatch(r'(?:P[áa]gina\s+)?\d+\s*(?:de|/)\s*\d+', s) or re.fullmatch(r'\d{1,3}', s): continue
        if re.search(r'P[áa]gina\s+\d+\s+de\s+\d+\s*$', s) and len(s) < 160: continue
        if freq[s] >= 3 and len(s) > 8 and not re.match(r'^\d', s) and (maiusc(s) or re.search(r'EDITAL|CONCURSO P[ÚU]BLICO|ISSN', s, re.I)): continue
        if freqn[norm(s)] >= 2 and len(s) > 8 and len(s) < 170 and not re.match(r'^\d', s) and re.search(ORG, s, re.I) and (maiusc(s) or re.match(r'EDITAL\s+N', s, re.I)) and not BL.match(s) and not re.search(r'c[óo]d(igo)?\s*:?\s*\d', s, re.I): continue
        S.append(s)
    while S and maiusc(S[-1]) and len(S[-1]) < 140 and not re.search(r'[.;]$', S[-1]) and not re.match(r'^\d', S[-1]): S.pop()      # cabeçalho da página do anexo seguinte
    return S

def nome_cargo(n):
    n = re.sub(r'^\s*' + PREF, '', n).strip(' .:–-—')
    n = re.sub(r'^(?:[A-Z](?:\.\d+)+\.?)\s+', '', n)
    n = re.sub(r'^(?:CARGO|EMPREGO|ESPECIALIDADE|[ÁA]REA(?: DE ATUA[ÇC][ÃA]O)?|PARA (?:O )?(?:CARGO|EMPREGO)S?)\s*[:\-–]?\s+', '', n, flags=re.I)
    n = re.sub(r'\s+', ' ', n).strip(' .:–-—')
    m = re.match(r'^(.{8,}?)\.\s+[%s]' % MAI, n)        # "Tecnologia da Informação. Fundamentos de computação" – o edital colou o primeiro tópico no nome
    return m.group(1) if m else n

def topicos(txt):
    txt = re.sub(r'(?:(?<=^)|(?<=[\s.;]))(\d{1,2}(?:\.\d{1,2}){0,3})\.(?=\s*[%s“"(]|\s*$)' % MAI, r'\1 ', txt)
    out, pend = [], ''
    for t in R.topicos(txt):
        t = re.sub(r'^[◊♦•▪➢]\s*', '', t).strip()
        if re.fullmatch(r'(?:[%s ]+\s)?CONHECIMENTOS\s+(?:ESPEC[ÍI]FICOS|B[ÁA]SICOS|GERAIS|COMPLEMENTARES)(?:\s.*)?' % MAI, t) and t.upper() == t: continue
        if t.endswith(':') and t.upper() == t and len(t) < 120: pend = (pend + ' ' + t).strip(); continue
        out.append((pend + ' ' + t).strip() if pend else t); pend = ''
    res = []
    for t in out:
        if len(re.findall(r'[.;] \d{1,2}(?:\.\d{1,2})* [%s]' % MAI, t)) >= 2:
            res += [p.strip() for p in re.split(r'(?<=[.;]) \d{1,2}(?:\.\d{1,2})* (?=[%s])' % MAI, t) if p.strip(' .;')]
        else: res.append(t)
    return [t for t in res if len(t.strip(' .;:')) > 2]

def limpa_nome(n):
    n = re.sub(r'^(?:\d{1,2}|[A-Z]\.\d{1,2})\.?\s+', '', n.strip())
    n = re.sub(r'^Para\s+tod[oa]s\s+(?:os|as)\s+\w+\s*[:\-–]?\s*', '', n, flags=re.I)
    return n.strip(' .:')

DI = re.compile(r'^\s*(?P<p>(?:\d{1,2}|[A-Z]\.\d{1,2})\.?\s+)?(?P<n>[%s][^.:;]{2,95}?)\s*[.:]\s+(?P<r>(?:\d{1,2}(?:\.\d{1,2})*\.?\s+|[%s“"(]).*)$' % (MAI, MAI))
def disciplina(s, prox):
    """Linha que abre disciplina fora de cargo: (nome, resto) ou None."""
    m = DI.match(s)
    if m and len(m.group('n').split()) <= 12:
        n, r, p = m.group('n').strip(), m.group('r'), (m.group('p') or '').strip(' .')
        num = re.match(r'(\d{1,2}(?:\.\d{1,2})*)', r)
        if maiusc(n) and not re.search(r'\bLEI\b|\bDECRETO\b|\bRESOLU', n): return limpa_nome(n), r
        if num and (num.group(1) in ('1', '1.1') or (p and num.group(1) == p + '.1')) and not re.match(r'(Lei|Decreto|Resolu|Portaria|Norma|Instru)', n): return limpa_nome(n), r
    num = re.match(r'^(?:\d{1,2}|[A-Z]\.\d{1,2})\.?\s+', s)
    fim = r'[;,:]$' if num else r'[.;,:]$'      # "1 Língua Portuguesa." sozinho na linha também abre disciplina
    if len(s) <= 95 and len(s.split()) <= 12 and re.match(r'^(?:(?:\d{1,2}|[A-Z]\.\d{1,2})\.?\s+)?[%s]' % MAI, s) and not re.search(fim, s) and s.count('.') <= (2 if num else 0) and not re.match(r'^\d+(\.\d+)+\s', s) and prox and re.match(r'^(?:1|1\.1)[\s.)]', prox):
        return limpa_nome(s), ''
    return None

def analisar(i):
    L = open(P + f'texto/{i}.txt', encoding='utf-8', errors='replace').read().split('\n')
    sec = secao(L)
    if not sec: return None, {'erro': 'sem anexo de conteúdo'}
    S = limpar(L, *sec)
    discs, cargos, avisos = [], [], []        # discs: [escopo, nome, texto, bloco]; escopo: 'todos' | ('nivel', frozenset) | ('cargo', idx)
    nivel, tipo, atual, cab_bloco = None, 'basicos', None, ''
    seg, cargo_no_seg, basicos_no_seg = 0, False, []        # segmento: do bloco de básicos até o próximo bloco de básicos depois de algum cargo
    def abre(escopo, nome, resto, bloco):
        nonlocal atual
        atual = [escopo, nome, resto or '', bloco]; discs.append(atual)
    pular = set()
    for k, s in enumerate(S):
        if k in pular: continue
        prox = S[k + 1] if k + 1 < len(S) else ''
        # título de bloco quebrado em duas linhas ("… ANALISTA DE DESENVOLVIMENTO E" / "FISCALIZAÇÃO AGROPECUÁRIA")
        if BL.match(s) and maiusc(s) and prox and maiusc(prox) and len(prox) < 70 and not re.search(r'[.;:]$', prox) and re.search(r'(?:\b(?:E|DE|DO|DA|DOS|DAS|PARA|EM)|[–\-,])\s*$', s) and not (A1.match(prox) or A2.match(prox) or BL.match(prox)):
            s = s + ' ' + prox; pular.add(k + 1); prox = S[k + 2] if k + 2 < len(S) else ''
        m = A3.match(s) or A1.match(s) or A2.match(s) or (A4.match(s) if A4.match(s) and maiusc(A4.match(s).group('n')) else None)
        if m and not (BL.match(s) and not A3.match(s) and not re.search(r'c[óo]d', s, re.I)):
            n = nome_cargo(m.group('n'))
            if re.match(r'CONHECIMENTOS', n, re.I): n = nome_cargo(re.split(r'[–\-—]|PARA O (?:CARGO|EMPREGO)(?: DE)?', n)[-1])
            nv = NIV.findall(s)
            if nv: nivel = frozenset(x.upper()[0] for x in nv)
            ja = [j for j, c in enumerate(cargos) if c['codigo'] == m.group('c') and c['nome'].upper() == n.upper()]
            if ja: abre(('cargo', ja[0]), n, m.group('r'), 'especificos'); continue      # o mesmo cargo aberto de novo: junta
            cargos.append({'nome': n, 'codigo': m.group('c'), 'nivel': seg}); cargo_no_seg = True
            abre(('cargo', len(cargos) - 1), n, m.group('r'), 'especificos'); continue
        b = BL.match(s)
        if b and len(s) < 260 and (maiusc(b.group('h')) or re.match(r'^\s*(?:[IVX\d]+[.\-– ]|[A-Z] )', s) or len(s) < 110):
            nv = NIV.findall(b.group('h'))
            if nv: nivel = frozenset(x.upper()[0] for x in nv)
            tipo = 'especificos' if re.match(r'ESPEC', b.group('t'), re.I) else 'basicos'
            cab_bloco = re.sub(r'\s+', ' ', b.group('h')).strip(' .:–-')
            if tipo == 'basicos':
                if cargo_no_seg: seg += 1; cargo_no_seg = False; basicos_no_seg = []
                basicos_no_seg.append(cab_bloco)
                if len(basicos_no_seg) > 1: avisos.append('dois blocos de básicos antes de qualquer cargo: ' + ' | '.join(x[:40] for x in basicos_no_seg))
            atual = None
            if b.group('r') and len(b.group('r')) > 30: abre(('nivel', seg), cab_bloco, b.group('r'), tipo)
            continue
        # linha de grupo (nível ou carreira) antes de cargo ou de bloco: só contexto
        if maiusc(s) and len(s) < 140 and not re.search(r'[.;]$', s) and not re.match(r'^\d', s) and prox and (A1.match(prox) or A2.match(prox) or BL.match(prox)):
            nv = NIV.findall(s)
            if nv: nivel = frozenset(x.upper()[0] for x in nv)
            continue
        if re.fullmatch(r'(?:Para|PARA)\s+tod[oa]s\s+(?:os|as)\s+\w+\s*:?', s, re.I): continue
        if atual is None or atual[0] == 'todos' or atual[0][0] == 'nivel':
            d = disciplina(s, prox)
            if d: abre(('nivel', seg), d[0], d[1], tipo); continue
            if atual is None:
                abre(('nivel', seg), cab_bloco or 'Conhecimentos', s, tipo); continue
        atual[2] += ' ' + s
    # monta
    niveis_disc = {d[0][1] for d in discs if d[0] != 'todos' and d[0][0] == 'nivel'}
    um_nivel = seg == 0
    comuns, por = [], [[] for _ in cargos]
    juntas = {}
    for d in discs:      # o mesmo cargo aberto mais de uma vez vira uma disciplina só
        if d[0] != 'todos' and d[0][0] == 'cargo':
            if d[0] in juntas: juntas[d[0]][2] += ' ' + d[2]; d[2] = ''
            else: juntas[d[0]] = d
    for esc, nome, txt, bloco in discs:
        ts = topicos(txt)
        if not ts or (nome == 'Conhecimentos' and len(ts) < 10): continue      # linhas soltas antes do primeiro bloco
        item = {'nome': nome, 'bloco': bloco, 'nomeBloco': '', 'questoes': 0, 'topicos': ts}
        if esc == 'todos' or (esc[0] == 'nivel' and um_nivel): comuns.append(item)
        elif esc[0] == 'nivel':
            alvo = [j for j, c in enumerate(cargos) if c['nivel'] == esc[1]]
            if not alvo: avisos.append(f'disciplina comum sem cargo no trecho {esc[1]}: {nome[:40]}')
            for j in alvo: por[j].append(item)
        else: por[esc[1]].append(item)
    vistos = collections.Counter(c['nome'].upper() for c in cargos)
    saida = {'dataProva': '', 'comuns': comuns, 'cargos': []}
    for j, c in enumerate(cargos):
        nome = c['nome'] if vistos[c['nome'].upper()] == 1 else f"{c['nome']} ({c['codigo']})"
        if por[j] or comuns: saida['cargos'].append({'cargo': nome, 'disciplinas': por[j]})
    # conferência
    cods = sorted(c['codigo'] for c in cargos)
    esp = 0
    for h in set(c[0] for c in cods):
        g = [int(c) for c in cods if c[0] == h]; esp += max(g) - min(g) + 1
    antes = "\n".join(L[:sec[0]])
    corpo = set(re.findall(r'c[óo]d(?:igo|\.)?\s*:?\s*(\d{3})\s*\)', antes, re.I))
    esps = [sum(len(d['topicos']) for d in por[j] if d['bloco'] == 'especificos' and d['nome'] == cargos[j]['nome']) for j in range(len(cargos))]
    rel = {'id': i, 'cargos': len(cargos), 'codigos': len(set(cods)), 'esperado_seq': esp, 'codigos_corpo': len(corpo), 'em_comum': len(corpo & set(cods)),
           'repetidos': [c for c, q in collections.Counter(cods).items() if q > 1], 'comuns': len(comuns), 'niveis': seg + 1,
           'topicos_comuns': sum(len(d['topicos']) for d in comuns), 'esp_min': min(esps) if esps else 0, 'esp_max': max(esps) if esps else 0,
           'cargos_sem_especifico': [cargos[j]['nome'][:40] for j in range(len(cargos)) if esps[j] < 3], 'avisos': avisos,
           'disc_grandes': [(d['nome'][:30], len(d['topicos'])) for d in comuns + [x for p in por for x in p] if len(d['topicos']) > 150][:5],
           'cargo_fora_da_curva': [(cargos[j]['nome'][:30], e) for j, e in enumerate(esps) if e > max(150, 3 * sorted(esps)[len(esps) // 2])],
           'nomes_ruins': [c['nome'][:40] for c in cargos if re.search(r'N[ÍI]VEL|CONHECIMENTOS|^\W*$', c['nome'], re.I) or len(c['nome']) < 4],
           'nomes_comuns': [d['nome'][:40] for d in comuns][:30]}
    return saida, rel

if __name__ == '__main__':
    ids = sys.argv[1:]
    os.makedirs(P + 'saida2', exist_ok=True)
    for i in ids:
        s, rel = analisar(i)
        json.dump(rel, open(P + f'saida2/{i}.rel.json', 'w'), ensure_ascii=False)
        if s is None: print(i, 'ERRO', rel); continue
        json.dump(s, open(P + f'saida2/{i}.json', 'w'), ensure_ascii=False, separators=(',', ':'))
        esp, corpo = rel['esperado_seq'], rel['codigos_corpo']
        ok = rel['cargos'] >= 2 and rel['codigos'] >= esp - (1 if rel['repetidos'] else 0) and (corpo == 0 or rel['em_comum'] == corpo) and not rel['cargos_sem_especifico'] and not rel['nomes_ruins'] and not rel['avisos'] and not rel['cargo_fora_da_curva']
        rel['aprovado'] = ok; json.dump(rel, open(P + f'saida2/{i}.rel.json', 'w'), ensure_ascii=False)
        print('OK ' if ok else '-- ', end='')
        print(i, f"cargos {rel['cargos']:3d} cód {rel['codigos']:3d}/{rel['esperado_seq']:3d} corpo {rel['em_comum']}/{rel['codigos_corpo']}", f"comuns {rel['comuns']:2d} ({rel['topicos_comuns']} tóp) trechos {rel['niveis']}",
              f"esp {rel['esp_min']}–{rel['esp_max']}", ('SEM-ESP ' + str(len(rel['cargos_sem_especifico']))) if rel['cargos_sem_especifico'] else '', ('REP ' + str(rel['repetidos'])) if rel['repetidos'] else '', rel['avisos'][:2] or '', rel['cargo_fora_da_curva'] or '', rel['nomes_ruins'] or '')
