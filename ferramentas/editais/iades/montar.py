"""uso: montar.py validar <ID> | montar <ID>... – lê esq/<ID>.rot e monta a estrutura em saida/<ID>.json"""
import sys, re, json, os
sys.path.insert(0, '/home/claude/editais')
import regras_cebraspe as R
B = '/home/claude/editais/iades/esq/'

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
    if len(linhas) != len(cand): er.append(f'esperadas {len(cand)} linhas (além da UNICO), vieram {len(linhas)}')
    for k, x in enumerate(linhas):
        m = re.fullmatch(r'(\d{4}) (C .{3,200}|T|D|X|G \d{4}(?:,\d{4})*)', x.strip())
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
    for n, r in rot.items():
        if r.startswith('G '):
            for g in r[2:].split(','):
                if int(g) not in cs: er.append(f'linha {n:04d}: G aponta {g}, que não é linha C')
    if not any(r == 'D' for r in rot.values()) and not any(r.startswith('C ') for r in rot.values()) and not extra: er.append('nenhuma disciplina (D) nem cargo (C)')
    return (rot, extra), er

def montar(i):
    (rot, extra), er = ler(i)
    if er: raise SystemExit('\n'.join(er))
    ls = json.load(open(B + f'{i}.linhas.json'))
    cargos = {}      # linha C -> nome
    if extra: cargos[-1] = extra
    for n, r in sorted(rot.items()):
        if r.startswith('C '): cargos[n] = r[2:].strip()
    discs = []
    escopo = 'todos' if not extra else [-1]
    atual = None
    for k, l in enumerate(ls):
        r = rot.get(k)
        if r and r.startswith('C '):
            m = re.match(r'^[^:]{3,200}:\s+(.{20,})$', l)
            escopo = [k]; atual = [escopo, cargos[k], m.group(1) if m else '', True]; discs.append(atual); continue
        if r == 'T':
            escopo = 'todos'; atual = None; continue
        if r and r.startswith('G '):
            escopo = [int(g) for g in r[2:].split(',')]; atual = None; continue
        if r == 'D':
            m = re.match(r'^([^:]{3,200}?)[:.]\s+(.*)$', l)
            ok = m and len(m.group(1)) <= 120 and re.match(r'^(?:\d{1,2}[.)]\s*|[A-Z][.)]\s*)?[%s]' % R.MAI, m.group(1)) and len(m.group(1).split()) <= 14
            nome, resto = (m.group(1), m.group(2)) if ok else (l, '')
            nome = re.sub(r'^(?:\d{1,2}|[A-Z])[.)]\s*', '', nome.strip())
            nome = re.sub(r'\s*\((?:[^()]*\b(?:PARA|EXCETO|SOMENTE|APENAS|COMUM|TODAS?|TODOS?)\b[^()]*)\)', '', nome, flags=re.I)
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
    comuns, por = [], {c: [] for c in cargos}
    for esc, nome, txt, implicita in discs:
        ts = topicos(txt)
        if not ts or (implicita and len(' '.join(ts)) < 40): continue
        if esc == 'todos':
            comuns.append({'nome': nome, 'bloco': 'basicos', 'nomeBloco': '', 'questoes': 0, 'topicos': ts})
        else:
            for c in esc:
                if c in por: por[c].append({'nome': nome, 'bloco': 'especificos', 'nomeBloco': '', 'questoes': 0, 'topicos': ts})
    if not cargos:
        raise SystemExit('nenhum cargo')
    s = {'dataProva': '', 'comuns': comuns, 'cargos': [{'cargo': cargos[c], 'disciplinas': por[c]} for c in sorted(cargos) if por[c] or comuns]}
    os.makedirs('/home/claude/editais/iades/saida', exist_ok=True)
    json.dump(s, open(f'/home/claude/editais/iades/saida/{i}.json', 'w'), ensure_ascii=False, separators=(',', ':'))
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
