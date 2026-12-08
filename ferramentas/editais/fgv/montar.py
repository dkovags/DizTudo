"""uso: montar.py validar <ID> | montar <ID>... – lê esq/<ID>.rot e monta a estrutura em saida/<ID>.json"""
import sys, re, json, os
sys.path.insert(0, '/home/claude/editais')
import regras_cebraspe as R
B = '/home/claude/editais/fgv/esq/'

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
            escopo = [k]; atual = [escopo, cargos[k], '', True]; discs.append(atual); continue
        if r == 'T':
            escopo = 'todos'; atual = None; continue
        if r and r.startswith('G '):
            escopo = [int(g) for g in r[2:].split(',')]; atual = None; continue
        if r == 'D':
            m = re.match(r'^([^:]{3,200}?)[:.]\s+(.*)$', l)
            nome, resto = (m.group(1), m.group(2)) if m and R.re.search(r'[%s]{3}' % R.MAI, m.group(1)) and m.group(1).upper() == m.group(1) else (l, '')
            atual = [escopo, nome.strip(' .:'), resto, False]
            discs.append(atual); continue
        if atual is not None and l:
            atual[2] += ' ' + l
    def topicos(txt):
        txt = re.sub(r'(?:(?<=^)|(?<=[\s.;]))(\d{1,2}(?:\.\d{1,2}){0,3})\.(?=\s*[%s“"(]|\s*$)' % R.MAI, r'\1 ', txt)
        return R.topicos(txt)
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
    os.makedirs('/home/claude/editais/fgv/saida', exist_ok=True)
    json.dump(s, open(f'/home/claude/editais/fgv/saida/{i}.json', 'w'), ensure_ascii=False, separators=(',', ':'))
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
