"""uso: BANCA=<banca> python3 conferir.py <ID>... – monta cada edital rotulado e diz se pode ser carregado.
Segura (não aprova) o edital em que a marcação deixou conteúdo de fora ou cargo sem conteúdo. Grava aprovados.txt e
retidos.txt (com o motivo) em esq/<BANCA>/."""
import sys, re, json, os, collections
sys.path.insert(0, '/home/claude/editais/novas')
import montar as M
BANCA = M.BANCA
RUIM_UNICO = re.compile(r'\b(CONCURSO|EDITAL|PREFEITURA|C[ÂA]MARA|POL[ÍI]CIA CIVIL DO ESTADO|MAGISTRATURA DO ESTADO|PROCESSO SELETIVO)\b', re.I)

CARGO_D = re.compile(r'^(AUDITOR|ANALISTA|T[ÉE]CNICO|AGENTE|ASSISTENTE|AUXILIAR|M[ÉE]DICO|ENFERMEIRO|PROFESSOR|PROCURADOR|ENGENHEIRO|OFICIAL|ESCRITUR[ÁA]RIO|FISCAL|MOTORISTA|ADVOGADO|CONTADOR)\\b', re.I)

def perdido(i, rot):
    """fração do texto da seção que não entrou em nenhuma disciplina (linha sem disciplina aberta)"""
    ls = json.load(open(M.B + f'{i}.linhas.json')); aberto = False; fora = dentro = 0
    for k, l in enumerate(ls):
        r = rot.get(k)
        if r and (r.startswith('C ') or r == 'D'): aberto = True; dentro += len(l); continue
        if r == 'T' or (r and r.startswith('G ')): aberto = True; continue
        if not l: continue
        if aberto: dentro += len(l)
        else: fora += len(l)
    return fora / max(1, fora + dentro)

def varios_trechos(i):
    """o conteúdo programático aparece em mais de um trecho do edital e o leitor ficou só com parte dele: há um título de
    anexo de conteúdo, solto e em maiúsculas, fora do índice, antes do trecho que o leitor pegou"""
    import esqueleto as E
    t = open(f'/home/claude/editais/novas/texto/{BANCA}/{i}.txt', errors='replace').read()
    ls = [l.strip() for l in t.split('\n')]
    sec = E.secao(t) or []
    eh_cp = lambda l: (E.INICIO.match(l) and len(l) < 90) or (E.ANEXO_CP.match(l) and len(l) < 140)
    reais = [k for k, l in enumerate(ls) if eh_cp(l) and l.upper() == l and not l.endswith('.') and k > 0.3 * len(ls)]
    if not reais or not sec: return False
    # a linha de conteúdo logo depois do primeiro título real tem de estar no trecho lido
    alvo = next((x for x in ls[reais[0] + 1:reais[0] + 8] if x and not eh_cp(x) and not E.F.FIM.match(x)), None)
    return alvo is not None and alvo not in {x.strip() for x in sec}

def conferir(i):
    (rot, extra), er = M.ler(i)
    if er: return ['marcação inválida']
    try: s = M.montar(i)
    except SystemExit as e: return [str(e)[:60]]
    m = []
    if not s['cargos']: return ['nenhum cargo com conteúdo']
    if extra and RUIM_UNICO.search(extra): m.append('cargo único sem nome de cargo')
    ncargos = sum(1 for r in rot.values() if r.startswith('C ')) + (1 if extra else 0)
    if len(s['cargos']) < ncargos: m.append(f'{ncargos - len(s["cargos"])} cargo(s) sem conteúdo')
    for c in s['cargos']:
        ts = sum(len(d['topicos']) for d in c['disciplinas'] + s['comuns'])
        if ts < 5: m.append('cargo com menos de 5 tópicos'); break
    if len(s['cargos']) > 1 and not s['comuns'] and any(not c['disciplinas'] for c in s['cargos']): m.append('cargo sem disciplina')
    if len(s['cargos']) > 3 and sum(1 for c in s['cargos'] if not c['disciplinas']) > len(s['cargos']) / 2: m.append('mais da metade dos cargos só com o conteúdo comum')
    for d in s['comuns'] + [d for c in s['cargos'] for d in c['disciplinas']]:
        if len(d['topicos']) > 200: m.append('disciplina com mais de 200 tópicos'); break
        if len(d['nome']) > 90 or not re.match(r'[A-Za-zÀ-ú]', d['nome']) or re.search(r'[,;]$|\b(?:de|da|do|e|em|para|com|nº)$', d['nome']): m.append('nome de disciplina que parece conteúdo'); break
    if any(CARGO_D.match(d['nome']) for d in s['comuns'] + [d for c in s['cargos'] for d in c['disciplinas']]): m.append('disciplina com nome de cargo')
    for c in s['cargos']:
        if len(c['cargo']) > 180 or re.search(r'\d{2}/\d{2}/\d{4}|P[áa]gina \d', c['cargo']): m.append('nome de cargo estranho'); break
    def ch(t): return re.sub(r'[^a-z]', '', __import__('unicodedata').normalize('NFD', t.lower()))
    com = {ch(d['nome']) for d in s['comuns']}
    for c in s['cargos']:
        ns = [ch(d['nome']) for d in c['disciplinas']]
        if len(ns) != len(set(ns)): m.append('disciplina repetida no mesmo cargo'); break
        # mesmo nome no comum e no cargo só é erro se o conteúdo se repete; "Conhecimentos Gerais" do grupo e o geral
        # da prova são blocos diferentes com o mesmo nome genérico (Idecan, 09/12/2026)
        dup = False
        for d in c['disciplinas']:
            k = ch(d['nome'])
            if k in com and k != 'conhecimentosespecificos':
                a = {t for x in s['comuns'] if ch(x['nome']) == k for t in x['topicos']}; b = set(d['topicos'])
                if not b or len(a & b) >= 0.5 * len(b): dup = True; break
        if dup: m.append('disciplina repetida no comum e no cargo'); break
    if len(s['cargos']) > 1:
        # cargo com três ou mais matérias próprias e sem Português é comum (procurador); com uma ou duas, é grupo que não o alcançou
        lp = [len(c['disciplinas']) >= 3 or any(ch(d['nome']).startswith('linguaportuguesa') for d in c['disciplinas'] + s['comuns']) for c in s['cargos']]
        if sum(lp) >= 0.6 * len(lp) and not all(lp): m.append('cargo sem Língua Portuguesa, que os outros têm')
    if varios_trechos(i): m.append('conteúdo programático em mais de um trecho do edital')
    p = perdido(i, rot)
    if p > 0.15: m.append(f'{round(100 * p)}% do anexo fora de qualquer disciplina')
    return m

if __name__ == '__main__':
    MANUAL = set(open(M.B + 'retidos_manual.txt').read().split()) if os.path.exists(M.B + 'retidos_manual.txt') else set()
    ap, ret = [], []; mot = collections.Counter()
    for i in sys.argv[1:]:
        if not os.path.exists(M.B + f'{i}.rot'): continue
        m = conferir(i) + (['retido na leitura do relatório de rotulagem'] if i in MANUAL else [])
        if m: ret.append(f'{i}\t' + '; '.join(m)); mot.update(re.sub(r'\d+', 'N', x) for x in m)
        else: ap.append(i)
    open(M.B + 'aprovados.txt', 'w').write(''.join(x + '\n' for x in ap)); open(M.B + 'retidos.txt', 'w').write(''.join(x + '\n' for x in ret))
    print('aprovados', len(ap), 'retidos', len(ret)); print(mot.most_common())
