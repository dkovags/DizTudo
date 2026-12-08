"""Leitor por regras do conteúdo programático de editais da FGV (protótipo).

Converte o anexo "CONTEÚDO PROGRAMÁTICO" da FGV para as convenções que o leitor do Cebraspe já entende
(seção "DOS OBJETOS DE AVALIAÇÃO", "CARGO N: nome", "DISCIPLINA: tópicos") e chama regras_cebraspe.ler.
"""
import re, sys, os
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import regras_cebraspe as R

MAI = R.MAI
MARCA = re.compile(r'^\s*[➢▪•●◆■□►✓\-–*·]\s*')
INICIO = re.compile(r'^\s*(ANEXO\s+[IVX\d]+\s*[–\-:]?\s*)?(D[OA]S?\s+)?CONTE[ÚU]DOS?\s+PROGRAM[ÁA]TICOS?\b', re.I)
FIM = re.compile(r'^\s*ANEXO\s+[IVX\d]+\b')
CARGO_EXPL = re.compile(r'^(?:CARGOS?|EMPREGOS?|FUN[ÇC][ÃA]O|ESPECIALIDADE|[ÁA]REA|PERFIL)\s*(?:\d+\s*)?[:–\-]\s*(.{3,200})$')
NIVEL = re.compile(r'^(CARGOS?\s+DE\s+)?N[ÍI]VEL\s+(SUPERIOR|M[ÉE]DIO|FUNDAMENTAL|T[ÉE]CNICO|INTERMEDI[ÁA]RIO)\b')
BLOCOS = re.compile(r'^(CONHECIMENTOS\s+(GERAIS|B[ÁA]SICOS|ESPEC[ÍI]FICOS|COMPLEMENTARES|COMUNS)|M[ÓO]DULO|BLOCO|GRUPO|EIXO|PARTE)\b')


def secao(texto):
    linhas = texto.split('\n')
    ini = None
    for i, l in enumerate(linhas):
        if INICIO.match(l.strip()) and len(l.strip()) < 90:
            ini = i
    if ini is None:
        return None
    fim = len(linhas)
    for i in range(ini + 1, len(linhas)):
        if FIM.match(linhas[i].strip()):
            fim = i
            break
    return linhas[ini + 1:fim]


def maiusculo(l):
    return bool(re.fullmatch(r'[%s0-9 ,/\-–&()ºª.:\'"]{3,200}' % MAI, l)) and re.search(r'[%s]{3}' % MAI, l) is not None


import json, unicodedata, collections
def _n(t):
    t = ''.join(c for c in unicodedata.normalize('NFD', t.upper()) if unicodedata.category(c) != 'Mn')
    return re.sub(r'\s+', ' ', re.sub(r'[^A-Z0-9 ]', ' ', t)).strip()
_D = json.load(open(os.environ.get('DISCIPLINAS_JSON', '/home/claude/classif/disciplinas.json')))
NOMES_DISC = sorted({_n(x) for v in _D.values() for x in [v['nome']] + v.get('apelidos', []) if len(_n(x)) >= 5}, key=len, reverse=True)
PALAVRAS_DISC = re.compile(r'^(DIREITO|LEGISLA|NOC|NOÇ|NOÇÕES|CONHECIMENTO|LINGUA|LÍNGUA|MATEM|RACIOC|INFORM|ETICA|ÉTICA|ATUALIDADE|ADMINISTRA|CONTABIL|ECONOMIA|ESTAT|AUDITORIA|GEST|HIST|GEOGRAF|PORTUGU|INGL|ESPANHOL|REDA|TEORIA|FUNDAMENTO|PRINC|TÓPICO|TOPICO)')


def eh_disciplina(l):
    n = _n(l)
    return bool(PALAVRAS_DISC.match(l.upper())) or any(n == d or n.startswith(d + ' ') for d in NOMES_DISC)


def converter(sec, corpo=''):
    """devolve as linhas no formato do leitor do Cebraspe"""
    ls = [MARCA.sub('', x).rstrip() for x in sec]
    ls = [x.strip() for x in ls]
    # cabeçalho e rodapé de página repetidos no anexo saem
    rep = collections.Counter(x for x in ls if x and len(x) < 120)
    ls = ['' if (x and rep[x] >= 3 and (maiusculo(x) or 'EDITAL' in x.upper() or 'Página' in x)) else x for x in ls]
    corpo_n = _n(corpo)
    out, ncargo = [], 0
    # índices das linhas não vazias, para olhar a próxima
    nao = [i for i, x in enumerate(ls) if x]
    prox = {nao[k]: (nao[k + 1] if k + 1 < len(nao) else None) for k in range(len(nao))}
    i = 0
    while i < len(ls):
        l = ls[i]
        if not l:
            out.append('')
            i += 1
            continue
        if re.fullmatch(r'\d{1,3}', l) or re.match(r'^(P[áa]gina|Pág\.)\s*\d', l):
            i += 1
            continue
        m = CARGO_EXPL.match(l)
        if m and maiusculo(m.group(1).split('(')[0]):
            ncargo += 1
            out += ['', f'CARGO {ncargo}: {m.group(1).strip(" .:")}', '']
            i += 1
            continue
        if NIVEL.match(l) and len(l) < 80:
            out += ['', 'CONHECIMENTOS ESPECÍFICOS', '']   # muda de nível: o que vem é por cargo
            i += 1
            continue
        if BLOCOS.match(l) and ':' not in l[:60]:
            out += ['', re.sub(r'^(M[ÓO]DULO|BLOCO|GRUPO|EIXO|PARTE)\b', 'BLOCO', l) if not l.startswith('CONHECIMENTOS') else l, '']
            i += 1
            continue
        # linha só em maiúsculas, sem dois-pontos, seguida de outro título em maiúsculas: nome de cargo
        j = prox.get(i)
        if maiusculo(l) and ':' not in l and not re.search(r'\d\.', l) and len(l) <= 160 and j is not None \
                and not l.startswith('(') and not eh_disciplina(l) and len(_n(l)) >= 4 and _n(l) in corpo_n:
            seg = ls[j]
            seg_titulo = ((maiusculo(seg) and ':' not in seg[:3]) or bool(R.cab_disc(seg)) or bool(BLOCOS.match(seg))
                          or bool(re.match(r'^[%s][%s ,/\-–&()]{3,120}?\.\s+[%s]' % (MAI, MAI, MAI), seg)))
            if seg_titulo and not re.match(r'^\d', seg):
                ncargo += 1
                out += ['', f'CARGO {ncargo}: {l.strip(" .:")}', '']
                i += 1
                continue
        # "LÍNGUA PORTUGUESA. Elementos..." -> "LÍNGUA PORTUGUESA: Elementos..."
        m = re.match(r'^([%s][%s ,/\-–&()]{3,120}?)\.\s+([%s].*)$' % (MAI, MAI, MAI), l)
        if m and re.search(r'[a-zà-ÿ]', m.group(2)[:40]):
            out.append(f'{m.group(1)}: {m.group(2)}')
            i += 1
            continue
        # "1. NORMA ORTOGRÁFICA. 2. ..." e "10.Poder Judiciário" -> numeração sem ponto, que o leitor já divide
        l = re.sub(r'(?:(?<=^)|(?<=[\s.;]))(\d{1,2}(?:\.\d{1,2}){0,3})\.(?=\s*[%s“"(]|\s*$)' % MAI, r'\1 ', l)
        out.append(l)
        i += 1
    return out, ncargo


def ler(texto, dica=None):
    sec = secao(texto)
    if sec is None:
        return None, ['sem anexo de conteúdo programático']
    ini = texto.find('\n'.join(sec[:3])) if sec else -1
    linhas, ncargo = converter(sec, texto[:ini] if ini > 0 else texto)
    # cabeçalho do edital (para o nome do cargo único) + seção convertida no formato do Cebraspe
    cab = re.sub(r'^\s*(?:\d+(?:\.\d+)*\s+)?(?:CARGO|EMPREGO)\s+\d+\s*:', '', texto[:3000], flags=re.M)
    novo = cab + '\n\n99 DOS OBJETOS DE AVALIAÇÃO\n\n99.1 CONHECIMENTOS\n\n' + '\n'.join(linhas) + '\n\nANEXO FIM\n'
    return R.ler(novo, dica)


if __name__ == '__main__':
    for arq in sys.argv[1:]:
        s, av = ler(open(arq, encoding='utf-8', errors='replace').read())
        if s is None:
            print(arq, 'NÃO LIDO', av)
            continue
        todas = s['comuns'] + [d for c in s['cargos'] for d in c['disciplinas']]
        print(arq, 'cargos', len(s['cargos']), 'disciplinas', len(todas), 'tópicos', sum(len(d['topicos']) for d in todas), 'avisos', av[:2])
