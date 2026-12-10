"""uso: montar.py validar <ID> | montar <ID>... – lê esq/<ID>.rot e monta a estrutura em saida/<ID>.json"""
import sys, re, json, os
sys.path.insert(0, '/home/claude/editais')
import regras_cebraspe as R
import regras_fgv as F
BANCA = os.environ.get('BANCA') or (sys.argv[3] if len(sys.argv) > 3 else '')
B = f'/home/claude/editais/novas/esq/{BANCA}/'

VIRT = {}
def ler(i):
    cand = [int(l.split(' |', 1)[0]) for l in open(B + f'{i}.txt') if re.match(r'^\d{4} \|', l)]
    try: linhas = [x.rstrip('\n') for x in open(B + f'{i}.rot', encoding='utf-8') if x.strip()]
    except FileNotFoundError: return None, [f'falta {B}{i}.rot']
    er, rot, extra = [], {}, None
    if linhas and linhas[0].startswith('UNICO'):
        m = re.fullmatch(r'UNICO (.{3,200})', linhas[0].strip())
        if m: extra = m.group(1).strip()
        else: er.append('a linha UNICO deve ser "UNICO nome do cargo"')
        linhas = linhas[1:]
    # cargos que o anexo não nomeia em linha própria (só recebem conteúdo comum de um nível): "CARGO A1 nome", no topo;
    # o nome tem de estar escrito no texto inteiro do edital, e a linha G os aponta por A1, A2...
    virt = {}
    while linhas and linhas[0].startswith('CARGO '):
        m = re.fullmatch(r'CARGO A(\d{1,3}) (.{3,200})', linhas[0].strip())
        if m: virt[int(m.group(1))] = m.group(2).strip()
        else: er.append('linha CARGO deve ser "CARGO A1 nome do cargo"')
        linhas = linhas[1:]
    VIRT[i] = virt
    if len(linhas) != len(cand): er.append(f'esperadas {len(cand)} linhas (além da UNICO), vieram {len(linhas)}')
    for k, x in enumerate(linhas):
        m = re.fullmatch(r'(\d{4}) (C .{3,200}|T|D|X|G (?:\d{4}|A\d{1,3})(?:,(?:\d{4}|A\d{1,3}))*)', x.strip())
        if not m: er.append(f'linha {k+1} fora do formato: {x[:60]}'); continue
        n = int(m.group(1))
        if k < len(cand) and n != cand[k]: er.append(f'linha {k+1}: número {m.group(1)} diferente do esperado {cand[k]:04d}'); continue
        rot[n] = m.group(2)
    import unicodedata
    def pal(t):
        t = ''.join(c for c in unicodedata.normalize('NFD', t.upper()) if unicodedata.category(c) != 'Mn')
        return {w for w in re.findall(r'[A-Z0-9]{3,}', t)}
    txt = {int(l.split(' |', 1)[0]): l.split(' |', 1)[1] for l in open(B + f'{i}.txt') if re.match(r'^\d{4} \|', l)}
    for n, r in rot.items():
        if r.startswith('C '):
            w = pal(r[2:]); base = pal(txt.get(n, '')); todo = pal(open(B + f'{i}.txt').read())
            if w and (len(w & base) < 0.5 * len(w) or not w <= todo):
                er.append(f'linha {n:04d}: o nome do cargo tem de vir da própria linha (ao menos metade das palavras) e só usar palavras escritas neste arquivo')
    cs = {n for n, r in rot.items() if r.startswith('C ')}
    if virt:
        try: inteiro = pal(open(f'/home/claude/editais/novas/texto/{BANCA}/{i}.txt', errors='replace').read())
        except FileNotFoundError: inteiro = set()
        for a, nome in virt.items():
            if not pal(nome) <= inteiro: er.append(f'CARGO A{a}: o nome só pode usar palavras escritas no edital')
        usados = {g for r in rot.values() if r.startswith('G ') for g in r[2:].split(',') if g.startswith('A')}
        for a in virt:
            if f'A{a}' not in usados: er.append(f'CARGO A{a} não é apontado por nenhuma linha G')
    for n, r in rot.items():
        if r.startswith('G '):
            for g in r[2:].split(','):
                if g.startswith('A'):
                    if int(g[1:]) not in virt: er.append(f'linha {n:04d}: G aponta {g}, que não tem linha CARGO')
                elif int(g) not in cs: er.append(f'linha {n:04d}: G aponta {g}, que não é linha C')
    if not any(r == 'D' for r in rot.values()) and not any(r.startswith('C ') for r in rot.values()) and not extra and not virt: er.append('nenhuma disciplina (D) nem cargo (C)')
    return (rot, extra), er

BLOCO = re.compile(r'^(?:\d{1,2}(?:\.\d{1,2})*\.?\s*)?CONHECIMENTOS\s+(ESPEC[ÍI]FICOS|GERAIS|B[ÁA]SICOS|COMPLEMENTARES)\b', re.I)
def nome_bloco(l):
    m = BLOCO.match(l)
    if not m: return 'Conhecimentos Gerais'
    return 'Conhecimentos ' + {'E': 'Específicos', 'G': 'Gerais', 'B': 'Básicos', 'C': 'Complementares'}[m.group(1)[0].upper()]

def montar(i):
    (rot, extra), er = ler(i)
    if er: raise SystemExit('\n'.join(er))
    ls = json.load(open(B + f'{i}.linhas.json'))
    cargos = {}      # linha C -> nome
    if extra: cargos[-1] = extra
    for a, nome in VIRT.get(i, {}).items(): cargos[-(100 + a)] = nome
    for n, r in sorted(rot.items()):
        if r.startswith('C '): cargos[n] = r[2:].strip()
    discs = []
    escopo = 'todos' if not extra else [-1]
    atual = None
    for k, l in enumerate(ls):
        r = rot.get(k)
        if r and r.startswith('C '):
            m = re.match(r'^[^:]{3,200}:\s+(.{20,})$', l)
            escopo = [k]; atual = [escopo, 'Conhecimentos Específicos', m.group(1) if m else '', True]; discs.append(atual); continue      # conteúdo do cargo sem título de matéria
        if r == 'T' or (r and r.startswith('G ')):
            escopo = 'todos' if r == 'T' else [-(100 + int(g[1:])) if g.startswith('A') else int(g) for g in r[2:].split(',')]
            # conteúdo logo abaixo do título do bloco, sem título de matéria: fica numa disciplina com o nome do bloco
            m = re.match(r'^[^:]{3,200}:\s+(.{20,})$', l)
            # G posto na primeira linha de conteúdo (cargo sem título no anexo): a linha é tópico, não título (09/12/2026)
            conteudo = '' if m else (l if len(l) > 60 and l[:30].upper() != l[:30] and not BLOCO.match(l) else '')
            nb = nome_bloco(l)
            # G de um cargo só (CARGO An do bloco específico) sem título de bloco na linha: é conteúdo específico
            if escopo != 'todos' and len(escopo) == 1 and not BLOCO.match(l): nb = 'Conhecimentos Específicos'
            atual = [escopo, nb, m.group(1) if m else conteudo, True]; discs.append(atual); continue
        if r in (None, 'X') and BLOCO.match(l) and l[:22].upper() == l[:22] and atual is not None and not atual[3]:
            # "CONHECIMENTOS ESPECÍFICOS" no meio do cargo, com uma matéria aberta: abre outra disciplina, para o que vem
            # abaixo não cair dentro da matéria anterior
            m = re.match(r'^[^:]{3,200}:\s+(.{20,})$', l)
            atual = [atual[0], nome_bloco(l), m.group(1) if m else '', True]; discs.append(atual); continue
        if r == 'D':
            m = re.match(r'^([^:]{3,200}?)(?::\s*|\.\s+|\s[–-]\s+)(.*)$', l)      # "Matéria: ...", "Matéria. ...", "Matéria – ..." 
            ok = m and len(m.group(1)) <= 120 and re.match(r'^(?:\d{1,2}(?:\.\d{1,2}){0,4}[.)]?\s+|\d{1,2}[.)]\s*|[A-Z][.)]\s*)?[%s]' % R.MAI, m.group(1)) and len(m.group(1).split()) <= 14
            nome, resto = (m.group(1), m.group(2)) if ok else (l, '')
            nome = re.sub(r'^(?:\d{1,2}(?:\.\d{1,2}){1,4}[.)]?\s+|\d{1,2}[.)]\s*|[A-Z][.)]\s*)', '', nome.strip())
            nome = re.sub(r'^[IVX]{1,4}\s*[-–.)]?\s+(?=[%s])' % R.MAI, '', nome)      # "IV Direito Penal", "I - DIREITO PENAL" 
            nome = re.sub(r'\s*\((?:[^()]*\b(?:PARA|EXCETO|SOMENTE|APENAS|COMUM|TODAS?|TODOS?)\b[^()]*)\)', '', nome, flags=re.I)
            nome = re.sub(r'^\(([^()]{3,})\)$', r'\1', nome.strip(' .:'))      # "(Direito Notarial e Registral)"
            atual = [escopo, nome.strip(' .:'), resto, False]
            discs.append(atual); continue
        if atual is not None and l:
            atual[2] += ' ' + l
    def topicos(txt):
        txt = re.sub(r'(?:(?<=^)|(?<=[\s.;]))(\d{1,2}(?:\.\d{1,2}){0,3})\.(?=\s*[%s“"(]|\s*$)' % R.MAI, r'\1 ', txt)
        ts = R.topicos(txt)
        out, pend = [], ''
        for t in ts:
            t = re.sub(r'^[◊♦•▪➢]\s*', '', t).strip()
            if re.fullmatch(r'(?:[%s ]+\s)?CONHECIMENTOS\s+(?:ESPEC[ÍI]FICOS|B[ÁA]SICOS|GERAIS|COMPLEMENTARES)(?:\s.*)?' % R.MAI, t) and t.upper() == t:
                continue        # cabeçalho de bloco que vazou para dentro da disciplina
            if t.endswith(':') and t.upper() == t and len(t) < 120:
                pend = (pend + ' ' + t).strip(); continue      # subtítulo: vai como prefixo do tópico seguinte
            out.append((pend + ' ' + t).strip() if pend else t); pend = ''
        res = []
        for t in out:       # numeração que o leitor deixou colada: "... coletivos. 4 Organização ... 4.1 Estado ..."
            if len(re.findall(r'[.;] \d{1,2}(?:\.\d{1,2})* [%s]' % R.MAI, t)) >= 2:
                res += [p.strip() for p in re.split(r'(?<=[.;]) \d{1,2}(?:\.\d{1,2})* (?=[%s])' % R.MAI, t) if p.strip(' .;')]
            else:
                res.append(t)
        return res
    comuns, por, extras = [], {c: [] for c in cargos}, []
    for esc, nome, txt, implicita in discs:
        if implicita:       # conteúdo sem linha de título que começa por "Língua Portuguesa – Leitura ...": a matéria dá o nome
            m = re.match(r'^\s*([%s][^:–.;]{2,70}?)\s*(?::|\s[–-])\s+(\S.*)$' % R.MAI, txt, re.S)
            if m and len(m.group(1).split()) <= 8 and any(F._n(m.group(1)).startswith(n) for n in F.NOMES_DISC): nome, txt = m.group(1).strip(), m.group(2)
        ts = topicos(txt)
        if not implicita and esc != 'todos' and len(esc) == 1:
            # "... sequências. Conhecimentos Específicos Plataforma .NET ..." no meio de uma matéria de um cargo só: o que vem
            # depois é o conteúdo específico do cargo, não a matéria aberta
            for k, t in enumerate(ts):
                m = re.match(r'^(?:Conhecimentos\s+Espec[íi]ficos|CONHECIMENTOS\s+ESPEC[ÍI]FICOS)\b\s*[:–-]?\s*(.*)$', t, re.S)
                if m and k >= 1 and len(ts) - k >= 3:
                    resto = ([m.group(1)] if len(m.group(1)) > 3 else []) + ts[k + 1:]
                    extras.append((esc, 'Conhecimentos Específicos', resto)); ts = ts[:k]; break
        if not ts or (implicita and (len(ts) < 3 or len(' '.join(ts)) < 120)): continue      # título de bloco sem conteúdo próprio
        if esc == 'todos':
            comuns.append({'nome': nome, 'bloco': 'basicos', 'nomeBloco': '', 'questoes': 0, 'topicos': ts})
        else:
            for c in esc:
                if c not in por: continue
                igual = [d for d in por[c] if d['nome'] == nome] if implicita else []
                if igual: igual[0]['topicos'] = igual[0]['topicos'] + ts      # dois trechos sem título no mesmo cargo: uma disciplina só
                else: por[c].append({'nome': nome, 'bloco': 'especificos', 'nomeBloco': '', 'questoes': 0, 'topicos': ts})
    for esc, nome, ts in extras:
        for c in esc:
            if c not in por: continue
            igual = [d for d in por[c] if d['nome'] == nome]
            if igual: igual[0]['topicos'] = igual[0]['topicos'] + ts
            else: por[c].append({'nome': nome, 'bloco': 'especificos', 'nomeBloco': '', 'questoes': 0, 'topicos': ts})
    if not cargos:
        raise SystemExit('nenhum cargo')
    s = {'dataProva': '', 'comuns': comuns, 'cargos': [{'cargo': cargos[c], 'disciplinas': por[c]} for c in sorted(cargos) if por[c] or comuns]}
    os.makedirs(f'/home/claude/editais/novas/saida/{BANCA}', exist_ok=True)
    json.dump(s, open(f'/home/claude/editais/novas/saida/{BANCA}/{i}.json', 'w'), ensure_ascii=False, separators=(',', ':'))
    return s

if __name__ == '__main__':
    if sys.argv[1] == 'validar':
        r, er = ler(sys.argv[2])
        if er: print('ERRO:\n  ' + '\n  '.join(er[:25])); sys.exit(1)
        print('OK', len(r[0]), 'linhas;', sum(1 for x in r[0].values() if x.startswith('C ')) + (1 if r[1] else 0), 'cargos;', sum(1 for x in r[0].values() if x == 'D'), 'disciplinas')
    else:
        for i in sys.argv[2:]:
            try:
                s = montar(i); todas = s['comuns'] + [d for c in s['cargos'] for d in c['disciplinas']]
                print(i, 'cargos', len(s['cargos']), 'comuns', len(s['comuns']), 'disciplinas', len(todas), 'tópicos', sum(len(d['topicos']) for d in todas))
            except SystemExit as e: print(i, 'ERRO', str(e)[:200])
