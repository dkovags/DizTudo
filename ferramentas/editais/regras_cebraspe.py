"""Leitor por regras do conteúdo programático de editais do Cebraspe (protótipo).

Entrada: texto do edital. Saída: (estrutura no formato de RegrasEdital::promptTodos, avisos).
Se a lista de avisos não estiver vazia, o edital não deve ser aceito sem conferência (vai para a IA).
"""
import re, json, sys, collections

MAI = 'A-ZÀ-ÖØ-Þ'
NIVEIS = 9   # até que nível da numeração o tópico é dividido (1 = só "1", "2"...; 9 = todos os subitens)
LONGO = 300  # tamanho máximo de um tópico
BLOCO = re.compile(r'^(?:\d+(?:\.\d+)*\s+)?CONHECIMENTOS\s+(GERAIS|B[ÁA]SICOS|ESPEC[ÍI]FICOS|COMPLEMENTARES|ESPECIALIZADOS)\b([^:]*)$')
CARGO = re.compile(r'^(?:\d+(?:\.\d+)*\s+)?(CARGOS?|EMPREGOS?|FUN[ÇC][ÃA]O|FUN[ÇC][ÕO]ES|ESPECIALIDADES?|[ÁA]REAS?|DISCIPLINAS?|PROGRAMAS?|CURSOS?|ATIVIDADES?|PERFIL|PERFIS|POSTOS?|[ÊE]NFASES?)\s+(\d+(?:\s*(?:,|E|A|AO|/)\s*\d+)*)\s*[:–-]\s*(.*)$')
DISC = re.compile(r'^([%s][%s0-9 ,/\-–()ºª.&]{2,140}?):\s*(.*)$' % (MAI, MAI))
GRUPO = re.compile(r'^(GRUPO|BLOCO|M[ÓO]DULO|PARTE|EIXO)\s+([IVX]{1,4}|\d{1,2})\b[^:]{0,80}$')
FIM = re.compile(r'^(ANEXO\b|\d+\s+D[AOE]S?\s+[%s]{3,})' % MAI)
NUM = re.compile(r'(?:^|(?<=[\s.;:]))(\d{1,2}(?:\.\d{1,2}){0,3})\.?\s+(?=[%s“"(\[]|[a-zà-ÿ]|\d{1,2}\s+de\s+[a-zç]{4,9}\s+e\s|\d{1,2}[ºª])' % MAI)
TIPO = {'GERAIS': 'basicos', 'BÁSICOS': 'basicos', 'BASICOS': 'basicos', 'ESPECÍFICOS': 'especificos', 'ESPECIFICOS': 'especificos',
        'COMPLEMENTARES': 'complementares', 'ESPECIALIZADOS': 'especializados'}


def secao(texto):
    linhas = texto.split('\n')
    ini = None
    for i, l in enumerate(linhas):
        if re.match(r'^\s*\d+\s+DOS\s+OBJETOS\s+DE\s+AVALIA', l):
            ini = i
    if ini is None:
        for i, l in enumerate(linhas):
            if re.match(r'^\s*ANEXO\s+[IVX\d]+\s*[–-]?\s*(D[OA]S?\s+)?(OBJETOS DE AVALIA|CONTE[ÚU]DO PROGRAM)', l.strip()):
                ini = i
            elif re.match(r'^\s*\d+(\.\d+)*\s+CONHECIMENTOS\s*$', l) and any(re.search(r'Nas provas,? ser[ãa]o avaliad', x) for x in linhas[i + 1:i + 4]):
                ini = i - 1
    if ini is None:
        return None
    fim = len(linhas)
    for i in range(ini + 1, len(linhas)):
        if FIM.match(linhas[i].strip()) and not re.match(r'^\d+\s+(DOS\s+OBJETOS|CONHECIMENTOS\s*$|HABILIDADES)', linhas[i].strip()):
            fim = i
            break
    # assinatura no fim do edital (nome em maiúsculas e o cargo de quem assina na linha seguinte) também encerra a seção
    for i in range(ini + 1, fim - 1):
        l = linhas[i].strip()
        if re.fullmatch(r'[%s][%s .]{8,60}' % (MAI, MAI), l) and len(l.split()) >= 2:
            seg = next((x.strip() for x in linhas[i + 1:i + 3] if x.strip()), '')
            if re.match(r'(Presidente|Secret[áa]ri|Diretor|Reitor|Prefeit|Ministr|Procurador|Defensor|Comandante|Superintendente|Coordenador|Desembargador|Governador|Delegad)', seg):
                fim = i
                break
    return linhas[ini + 1:fim]


def niveis_dos_cargos(texto):
    """número do cargo -> superior | medio | fundamental, pelo requisito na descrição dos cargos (antes da seção de objetos)."""
    r = {}
    pos = [(m.start(), int(m.group(1))) for m in re.finditer(r'^\s*(?:\d+(?:\.\d+)*\s+)?(?:CARGO|EMPREGO)\s+(\d+)\s*:', texto, re.M)]
    nivel_secao = None
    for i, (p, n) in enumerate(pos):
        if n in r:
            continue
        antes = texto[max(0, p - 400):p].upper()
        m = re.findall(r'N[ÍI]VEL\s+(SUPERIOR|M[ÉE]DIO|INTERMEDI[ÁA]RIO|FUNDAMENTAL)\s*$', antes, re.M)
        if m:
            nivel_secao = m[-1]
        bloco = texto[p:pos[i + 1][0] if i + 1 < len(pos) else p + 1500][:1500].lower()
        if re.search(r'requisito[s]?:[^\n]{0,200}(n[íi]vel superior|curso superior|gradua[çc][ãa]o|bacharel|licenciatura)', bloco, re.S):
            r[n] = 'superior'
        elif re.search(r'requisito[s]?:[^\n]{0,200}(n[íi]vel m[ée]dio|ensino m[ée]dio|n[íi]vel intermedi[áa]rio|t[ée]cnico)', bloco, re.S):
            r[n] = 'medio'
        elif re.search(r'requisito[s]?:[^\n]{0,200}(fundamental)', bloco, re.S):
            r[n] = 'fundamental'
        elif nivel_secao:
            r[n] = 'superior' if 'SUPERIOR' in nivel_secao else 'fundamental' if 'FUNDAMENTAL' in nivel_secao else 'medio'
    return r


UNID = r'(?:CARGOS?|EMPREGOS?|PERFIL|PERFIS|[ÁA]REAS?|ESPECIALIDADES?|FUN[ÇC][ÃA]O|FUN[ÇC][ÕO]ES)'
ROMANO = re.compile(r'(?:^|(?<=[.;:]\s))([IVX]{1,4})\s+([%s][%s ,/–-]{3,90}):\s' % (MAI, MAI))


SUBTIT = re.compile(r'(?:^|(?<=[.;]\s))()([%s][%s ,/–-]{7,90})(?::\s(?=1\s)|\s(?=1\s+[%s][a-zà-ÿ]))' % (MAI, MAI, MAI))


def sem_acento(t):
    import unicodedata
    return re.sub(r'\s+', ' ', ''.join(c for c in unicodedata.normalize('NFD', t.upper()) if unicodedata.category(c) != 'Mn')).strip()


def juntar(linhas):
    """Junta as linhas de um título quebrado dentro de parênteses: 'DISCIPLINA (EXCETO PARA O CARGO 1: X –' + 'ESPECIALIDADE: Y): 1 ...'."""
    r, i = [], 0
    while i < len(linhas):
        l = linhas[i].strip()
        if re.fullmatch(r'\d{1,3}', l):          # número de página solto
            i += 1
            continue
        a = l.find('(')
        if a > 3 and l.count('(') > l.count(')') and re.fullmatch(r'[%s0-9 ,/\-–.ºª&:]+' % MAI, l[:a]):
            j = i
            while j + 1 < len(linhas) and j - i < 4 and l.count('(') > l.count(')') and linhas[j + 1].strip():
                j += 1
                l += ' ' + linhas[j].strip()
            i = j
        elif (re.fullmatch(r'[%s][%s0-9 ,/\-–&()ºª]{3,140}' % (MAI, MAI), l) and (i == 0 or not linhas[i - 1].strip())
              and not BLOCO.match(l) and not CARGO.match(l) and not GRUPO.match(l) and not FIM.match(l)
              and not re.match(r'^(CONHECIMENTOS|HABILIDADES|ANEXO)\b', l)
              and (lambda prox: bool(prox) and re.match(r'1\.?\s+[%s]' % MAI, prox) is not None)(next((x.strip() for x in linhas[i + 1:i + 3] if x.strip()), ''))):
            j = i + 1
            while not linhas[j].strip():
                j += 1
            l = l + ': ' + linhas[j].strip()
            i = j
        elif (i + 1 < len(linhas) and (i == 0 or not linhas[i - 1].strip() or BLOCO.match(linhas[i - 1].strip()) or CARGO.match(linhas[i - 1].strip()))
              and re.fullmatch(r'[%s][%s0-9 ,/\-–&]{10,120}' % (MAI, MAI), l) and not BLOCO.match(l) and not CARGO.match(l) and not GRUPO.match(l)
              and (len(l) >= 60 or re.search(r'(?: (?:E|DE|DA|DO|DAS|DOS|EM|PARA|COM|NO|NA|À|A)|[,–-])$', l))
              and re.match(r'[%s][%s ,/\-–&]{1,90}:(?:\s|$)' % (MAI, MAI), linhas[i + 1].strip())
              and not CARGO.match(linhas[i + 1].strip())):
            prox = linhas[i + 1].strip()
            l = (l[:-1] + prox) if re.search(r'[%s]-$' % MAI, l) else (l + ' ' + prox)
            i += 1
        r.append(l)
        i += 1
    return r


def cab_disc(l):
    """Título de disciplina: maiúsculas até os dois-pontos fora de parênteses. Devolve (nome, resto) ou None."""
    prof = 0
    for k, ch in enumerate(l[:420]):
        if ch == '(':
            prof += 1
        elif ch == ')':
            prof = max(0, prof - 1)
        elif ch == ':' and prof == 0:
            nome, resto = l[:k].strip(), l[k + 1:].strip()
            fora = re.sub(r'\([^()]*\)', '', nome)
            if not (2 < len(fora) <= 140) or not re.fullmatch(r'[%s][%s0-9 ,/\-–ºª.&]*' % (MAI, MAI), fora.strip()):
                return None
            if re.search(r'[a-zà-ÿ]', fora):   # minúsculas só entre parênteses ("(Primeira e Segunda Fases)")
                return None
            if resto and not re.match(r'[%s0-9“"(\[]' % MAI, resto):   # "TBJ: coeficiente..." é texto corrido
                return None
            if re.match(r'\d', resto) and not re.match(r'\d{1,2}(?:\.\d{1,2})*\.?(?:$|\s+(?:[%sa-zà-ÿ“"(]|\d{1,2}[ºª]))' % MAI, resto):
                return None
            return nome, resto
    return None


def escopo_disc(nome):
    """'X (EXCETO PARA OS CARGOS 5 E 6)' -> ('X', {'menos': [5, 6]}); sem restrição -> (nome, None); não resolvido -> (nome, 'aviso')."""
    m = re.search(r'\s*\(([^()]*\b(?:EXCETO|SOMENTE|APENAS|EXCLUSIVAMENTE)\b[^()]*)\)\s*$', nome)
    if not m:
        return nome, None
    dentro, base = m.group(1), nome[:m.start()].strip()
    if re.search(r'DISCURSIVA|PROVA DE REDA', dentro):
        return base, {'fora': True}
    ns = []
    for mm in re.finditer(UNID + r'\s+(\d+(?:\s*(?:,|E|A|AO)\s*\d+)*)', dentro):
        ns += numeros(mm.group(1))
    if not ns:
        mm = re.search(UNID + r'\s*(?:/\s*' + UNID + r'\s*)?(?:DE|DA|DO|DAS|DOS|:)?\s+(.{4,})$', dentro)
        if not mm:
            return base, 'aviso'
        return base, {'nomes': mm.group(1).strip(' .'), 'modo': 'menos' if 'EXCETO' in dentro else 'so', 'orig': nome}
    return base, ({'menos': sorted(set(ns))} if 'EXCETO' in dentro else {'so': sorted(set(ns))})


def numeros(spec):
    ns = [int(x) for x in re.findall(r'\d+', spec)]
    if re.search(r'\d+\s*(?:A|AO)\s*\d+', spec) and len(ns) == 2 and ns[0] < ns[1]:
        return list(range(ns[0], ns[1] + 1))
    return ns


def proximo(ant, novo):
    """novo é continuação plausível da numeração depois de ant? (listas de inteiros)"""
    if ant is None:
        return novo == [1] or novo == [1, 1] or (len(novo) == 1 and novo[0] <= 2)
    for d in range(1, min(len(ant), len(novo)) + 1):   # incrementa no nível d
        if novo[:d - 1] == ant[:d - 1] and novo[d - 1] == ant[d - 1] + 1 and len(novo) == d:
            return True
    return len(novo) == len(ant) + 1 and novo[:-1] == ant and novo[-1] in (0, 1)   # desce um nível


def aceita(ant, n, fronteira):
    if proximo(ant, n):
        return True
    if not fronteira or ant is None or len(n) > len(ant) + 1:
        return False
    if n[0] < ant[0] or n[0] > ant[0] + 2:
        return False
    return len(n) >= 2 if n[0] == ant[0] else True


def topicos(txt):
    txt = re.sub(r'\s+', ' ', txt).strip()
    ms = list(ROMANO.finditer(txt))
    ocup = [(m.start(), m.end()) for m in ms]
    ms += [m for m in SUBTIT.finditer(txt) if re.search(r'[%s]{5}' % MAI, m.group(2)) and not any(a <= m.start() < b or m.start() <= a < m.end() for a, b in ocup)]
    ms.sort(key=lambda m: m.start())
    if not ms:
        return _topicos(txt)
    if ms:
        r, ini = [], 0
        if ms[0].start() > 3:
            r += _topicos(txt[:ms[0].start()])
        for i, m in enumerate(ms):
            r += _topicos(txt[m.end():ms[i + 1].start() if i + 1 < len(ms) else len(txt)])
        return r
    return _topicos(txt)


def _topicos(txt):
    txt = txt.strip()
    # Numeração dos tópicos: escolhe a maior cadeia crescente de números (o edital pula, repete e erra números,
    # e o texto traz números que não são de tópico – "Windows 10", "NR 9"); fim de frase antes do número pesa mais.
    cand = []
    for m in NUM.finditer(txt):
        n = [int(x) for x in m.group(1).split('.')]
        fronteira = m.start() == 0 or txt[:m.start()].rstrip()[-1:] in '.;:)'
        if re.match(r'[a-zà-ÿ]', txt[m.end():m.end() + 1]) and not (len(n) >= 2 and fronteira):
            continue   # "versão 6 ou superior", "NR 9 e NR 23": número do texto, não do tópico
        cand.append((m.start(), m.end(), n, 1.0 if fronteira else 0.8))
    cand = cand[:600]
    melhor, veio = [0.0] * len(cand), [-1] * len(cand)
    for j, (_, _, nj, pj) in enumerate(cand):
        melhor[j] = pj if nj[0] <= 2 and (len(nj) == 1 or nj[1] <= 1) else pj - 0.6
        for i in range(j):
            ni = cand[i][2]
            if melhor[i] <= 0:
                continue
            if not (ni < nj):
                # número repetido ou que volta (erro do edital: "13 Cinética. 14 Equilíbrio. 13 Eletroquímica"): só em fim de frase
                if pj >= 1.0 and len(nj) <= 2 and abs(nj[0] - ni[0]) <= 2 and melhor[i] + 0.5 > melhor[j]:
                    melhor[j], veio[j] = melhor[i] + 0.5, i
                continue
            if nj[0] - ni[0] > 2 or len(nj) > len(ni) + 1:
                continue
            if nj[0] == ni[0] and len(nj) == len(ni) and nj[-1] - ni[-1] > 3 and nj[:-1] == ni[:-1]:
                continue   # 2.1 -> 2.9 de uma vez não é sequência
            bonus = 0.3 if proximo(ni, nj) else 0.0
            if melhor[i] + pj + bonus > melhor[j]:
                melhor[j], veio[j] = melhor[i] + pj + bonus, i
    cortes = []
    if cand:
        j = max(range(len(cand)), key=lambda k: melhor[k])
        while j >= 0 and melhor[j] > 0:
            if len(cand[j][2]) <= NIVEIS:
                cortes.append((cand[j][0], cand[j][1]))
            j = veio[j]
        cortes.reverse()
    if len(cortes) >= 2:
        partes = [txt[cortes[i][1]:(cortes[i + 1][0] if i + 1 < len(cortes) else len(txt))] for i in range(len(cortes))]
        cabeca = txt[:cortes[0][0]].strip()
        if len(cabeca) > 3:
            partes.insert(0, cabeca)
    else:
        txt = re.sub(r'^1\s+(?=[%s])' % MAI, '', txt)
        partes = re.split(r'(?<=[a-zà-ÿ0-9)])[.;]\s+(?=[%s])' % MAI, txt)
    r = []
    for p in partes:
        p = p.strip(' .;')
        while len(p) > LONGO:   # tópico longo: corta em ponto e vírgula ou ponto
            c = max(p.rfind('; ', 0, LONGO), p.rfind('. ', 0, LONGO))
            if c < 40:
                c = LONGO - 3
            r.append(p[:c].strip(' .;'))
            p = p[c + 1:].strip(' .;')
        if len(p) > 2:
            r.append(p)
    return r


def ler(texto, dica=None):
    avisos = []
    texto = texto.replace('‐', '-').replace('‑', '-').replace('­', '')
    sec = secao(texto)
    if sec is None:
        return None, ['sem seção de objetos de avaliação']
    blocos = []          # [tipo, nomeBloco, escopo(None=todos | lista de números), [disciplinas]]
    cargos = {}          # número -> nome
    atual = None         # bloco corrente
    disc = None
    cargo_aberto = None  # (números, linhas do nome ainda em aberto)
    tipo, nome_bloco = None, None
    iniciou = False

    def novo_bloco(escopo):
        nonlocal atual, disc
        atual = [tipo or '', nome_bloco, escopo, []]
        blocos.append(atual)
        disc = None

    vazia = True
    for k, x in enumerate(sec):
        ma = re.search(r'\s([%s]{3,}(?: (?:[%s]{2,}|D[AEO]S?))+ [%s]{3,}) (Presidente|Secret[áa]ri[oa]|Diretor[a]?|Reitor[a]?|Prefeit[oa]|Superintendente|Coordenador[a]?) ' % (MAI, MAI, MAI), x)
        if ma:
            sec = sec[:k] + [x[:ma.start()]]
            break
    for bruta in juntar(sec):
        l = bruta.strip()
        apos_vazia, vazia = vazia, not l
        if not l:
            cargo_aberto = None
            continue
        if re.match(r'^\d+(\.\d+)*\s+CONHECIMENTOS\s*$', l):
            iniciou = True
            continue
        m = BLOCO.match(l)
        if m and not re.search(r':\s*\d', l):
            iniciou = True
            tipo = TIPO.get(m.group(1).upper(), 'especificos')
            nome_bloco = re.sub(r'^\d+(\.\d+)*\s+', '', l)
            resto = m.group(2).upper()
            escopo = None
            mm = re.search(r'CARGOS?\s+(\d+(?:\s*(?:,|E|A|AO)\s*\d+)*)', resto)
            if mm:
                escopo = numeros(mm.group(1))
            elif re.search(r'EXCETO|SOMENTE|APENAS|CARREIRA', resto):
                avisos.append('escopo do bloco não resolvido: ' + l[:80])
            elif re.search(r'N[ÍI]VEL\s+(SUPERIOR|M[ÉE]DIO|INTERMEDI[ÁA]RIO|FUNDAMENTAL)', resto):
                escopo = 'nivel:' + ('superior' if 'SUPERIOR' in resto else 'fundamental' if 'FUNDAMENTAL' in resto else 'medio')
            novo_bloco(escopo)
            cargo_aberto = None
            continue
        m = CARGO.match(l)
        if m and not re.search(r'^\d+(\.\d+)*\s+[A-Za-z]', m.group(3)[:6]):
            ns = numeros(m.group(2))
            nome = m.group(3).strip(' :')
            junto = re.match(r'^(.{3,160}?):\s+(\d+(?:\.\d+)*\s+[%s].*)$' % MAI, m.group(3))   # "CARGO 1: NOME: 1 Tópico. 2 ..."
            if junto:
                nome = junto.group(1).strip()
            for n in ns:
                cargos.setdefault(n, nome)
            if tipo is None:
                tipo, nome_bloco = 'especificos', None
            novo_bloco(ns)
            cargo_aberto = ns if not nome or l.endswith(('–', '-', ':')) or len(l) > 85 else None
            if junto:
                disc = {'nome': '', 'txt': junto.group(2)}
                atual[3].append(disc)
                cargo_aberto = None
            continue
        if GRUPO.match(l):
            nome_bloco = l
            novo_bloco(atual[2] if atual is not None else None)
            cargo_aberto = None
            continue
        if disc is not None and not disc.get('fora') and disc['txt'].strip() and len(disc['txt']) < 130 and not re.search(r'[a-zà-ÿ]', disc['txt']):
            disc['txt'] += ' ' + l      # título ainda em aberto: "...: I" / "...: NOÇÕES DE DIREITO" continua na linha seguinte
            continue
        if disc is not None and not disc.get('fora') and not apos_vazia and re.search(r'(?:[.;:]\s)(?:[IVX]{1,4}\s+)?[%s]{2,}(?:[ ,/–-]+[%s]{1,})+$' % (MAI, MAI), disc['txt']):
            disc['txt'] += ' ' + l
            continue
        m = re.match(r'^(?:CARGO|EMPREGO)\s*:\s*([%s][^a-zà-ÿ]{3,150})$' % MAI, l)
        if m and apos_vazia and tipo is not None:
            n = 1000 + len(cargos)      # cargo sem número no edital
            cargos[n] = m.group(1).strip(' :')
            novo_bloco([n])
            cargo_aberto = [n] if l.endswith(('–', '-')) else None
            continue
        cd = cab_disc(l)
        if cd is None and apos_vazia:   # "NOÇÕES DE PROCESSO LEGISLATIVO. 1 Princípios..." (ponto no lugar dos dois-pontos)
            mp = (re.match(r'^([%s][%s ,/–-]{5,120})\.\s+(1\s+[%s].*)$' % (MAI, MAI, MAI), l)
                  or re.match(r'^([%s][%s ,/–-]{8,140}?)\s+(1(?:$|\s+[%s][a-zà-ÿ].*$))' % (MAI, MAI, MAI), l))   # título sem dois-pontos
            if mp and re.search(r'[%s]{4,}\s+[%s ]*[%s]{4,}' % (MAI, MAI, MAI), mp.group(1)):
                cd = (mp.group(1).strip(), mp.group(2))
        if cd and cargo_aberto and cd[1] and not re.search(r'[a-zà-ÿ0-9]', cd[1]) and len(l) < 130:
            for n in cargo_aberto:      # "ESPECIALIDADE: CIÊNCIAS CONTÁBEIS" na linha seguinte ao cargo: é parte do nome
                cargos[n] = (cargos[n] + ' ' + l).strip(' :')
            continue
        rom = bool(cd) and bool(re.match(r'[IVX]{1,4}\s+[%s]{2}' % MAI, cd[0]))
        if rom and disc is not None and not disc.get('fora') and not disc.get('romano') and disc['txt'].strip():
            disc['txt'] = disc['txt'].rstrip(' .;') + '. ' + l      # subtítulo da disciplina corrente
            continue
        if rom:
            cd = (re.sub(r'^[IVX]{1,4}\s+', '', cd[0]), cd[1])
        m = None
        esc = None
        if cd:
            nome_d, esc = escopo_disc(cd[0])
            m = (nome_d, cd[1])
        if m and atual is not None and ('DISCURSIVA' in m[0] or re.match(r'(REFER[ÊE]NCIAS|BIBLIOGRAFIA)', m[0]) or (isinstance(esc, dict) and esc.get('fora'))):
            disc = {'nome': m[0], 'txt': '', 'fora': True}   # conteúdo só da prova discursiva: fica de fora
            cargo_aberto = None
            continue
        if m and atual is None and iniciou and re.match(r'^\s*(\d+(\.\d+)*\s+)?\S', m[1]) and len(m[1]) > 20:
            novo_bloco(None)   # disciplinas sem título de bloco (edital sem "conhecimentos básicos/específicos")
        if m and atual is not None and not re.match(r'^(OBS|NOTA|ATEN[ÇC][ÃA]O)', l):
            disc = {'nome': m[0], 'txt': m[1]}
            if rom:
                disc['romano'] = True
            if esc == 'aviso':
                avisos.append('escopo da disciplina não resolvido: ' + cd[0][:90])
                disc['nome'] = cd[0]
            elif esc:
                disc['esc'] = esc
            atual[3].append(disc)
            cargo_aberto = None
            continue
        if cargo_aberto and disc is None and len(l) < 110 and l.upper() == l:   # nome do cargo em mais de uma linha
            for n in cargo_aberto:
                cargos[n] = (cargos[n] + ' ' + l).strip(' :')
            continue
        if disc is not None:
            disc['txt'] += ' ' + l
        elif atual is not None and len(l) > 60 and re.match(r'^\d+\s+[%s]' % MAI, l):   # conteúdo do cargo sem nome de disciplina
            disc = {'nome': '', 'txt': l}
            atual[3].append(disc)

    if not cargos:
        # edital de cargo único: todo o conteúdo é dele; o nome vem da seção "DO CARGO" ou da dica (nome do concurso)
        if not any(b[3] for b in blocos):
            return None, avisos + ['nenhuma disciplina encontrada na seção']
        numerados = set(int(x) for x in re.findall(r'^\s*(?:\d+(?:\.\d+)*\s+)?(?:CARGO|EMPREGO)\s+(\d+)\s*:', texto, re.M))
        if len(numerados) > 1:
            # vários cargos e conteúdo sem divisão por cargo: o conteúdo é o mesmo para todos
            if any(re.match(r'^(CARGO|EMPREGO|ESPECIALIDADE|[ÁA]REA|PARA O)', x.strip().upper()) for x in sec):
                return None, avisos + [f'{len(numerados)} cargos no edital e divisão por cargo não reconhecida na seção']
            for mm in re.finditer(r'^\s*(?:\d+(?:\.\d+)*\s+)?(?:CARGO|EMPREGO)\s+(\d+)\s*:\s*(.{3,140})$', texto, re.M):
                cargos.setdefault(int(mm.group(1)), mm.group(2).strip(' .:'))
        if cargos:
            pass
        else:
          unico = True
          cands = []
          for m in (re.search(r'^\s*(?:\d+(?:\.\d+)*\s+)?(?:CARGO|EMPREGO)(?:\s+1)?\s*:\s*(.{4,140})$', texto, re.M),
                    re.search(r'^\s*\d+\s+D[OA]\s+(?:CARGO|EMPREGO|FUN[ÇC][ÃA]O)[^\n]*\n+\s*\d+\.1\s+([%s][^\n]{3,140})$' % MAI, texto, re.M)):
              if m:
                  cands.append(m.group(1).strip())
          # título do edital (linhas antes de "EDITAL Nº"): "... NO CARGO DE X", "... CURSO DE FORMAÇÃO DE OFICIAIS", "CONTRATAÇÃO DE X"
          cab = re.split(r'\n\s*EDITAL\s+(?:DE\s+ABERTURA\s+)?(?:CONCURSO\s+\S+\s+)?N', texto[:3000])[0]
          cab = re.sub(r'\s+', ' ', ' '.join(x.strip() for x in cab.split('\n') if x.strip() and not re.fullmatch(r'\d+', x.strip())))
          for pad in (r'(?:CARGOS?|EMPREGOS?)\s+(?:EFETIVOS?\s+(?:E\s+TEMPOR[ÁA]RIOS\s+)?)?DE\s+(.{4,140})$',
                      r'VAGAS\s+NO\s+(CURSO\s+DE\s+FORMA[ÇC][ÃA]O\s+DE\s+\S+)',
                      r'CONTRATA[ÇC][ÃA]O(?:,[^,]*,)?\s+DE\s+(.{4,140})$',
                      r'(OUTORGA\s+DE\s+DELEGA[ÇC][ÕO]ES.{0,90}|ATIVIDADE\s+NOTARIAL\s+E\s+DE\s+REGISTRO)',
                      r'CONCURSO\s+P[ÚU]BLICO\s+N\S*\s+\d+\s*[‐–-]\s*(.{4,140})$'):
              t = re.search(pad, cab)
              if t:
                  cands.append(t.group(1).strip().title())
          cands = [c for c in cands if not re.match(r'^(DESCRI|REQUISIT|REMUNERA|JORNADA|ATRIBUI|N[ÍI]VEL)', c.upper()) and 'NÍVEL SUPERIOR E' not in c.upper()]
          nome = (cands[0] if cands else '') or (dica or '')
          if not nome:
              avisos.append('cargo único sem nome identificado')
              nome = 'Cargo único'
          cargos[1] = nome.strip(' .:')
          for b in blocos:
              if b[2] is None and b[0] not in ('basicos', ''):
                  b[2] = [1]
    maior = max([int(x) for x in re.findall(r'^\s*(?:CARGO|EMPREGO)\s+(\d+)\s*:', texto, re.M)] or [0])
    if maior > max(cargos):
        avisos.append(f'cargos no edital até {maior}, na seção até {max(cargos)}')

    # cargos com o mesmo nome (a seção corta o complemento): busca o nome completo na descrição dos cargos,
    # com a linha seguinte entre parênteses; se não achar, acrescenta o número do cargo
    vistos = collections.Counter(re.sub(r'\s+', ' ', v) for v in cargos.values())
    for n in [n for n in cargos if vistos[re.sub(r'\s+', ' ', cargos[n])] > 1]:
        mm = re.search(r'^\s*(?:\d+(?:\.\d+)*\s+)?(?:CARGO|EMPREGO)\s+%d\s*:\s*([^\n]+)\n\s*(\([^)\n]{3,120}\))' % n, texto, re.M)
        cargos[n] = (cargos[n].strip() + ' ' + mm.group(2)) if mm else '%s (cargo %d)' % (cargos[n].strip(), n)
    niveis = niveis_dos_cargos(texto)
    for b in blocos:
        if isinstance(b[2], str):
            alvo = b[2].split(':')[1]
            ns = [n for n in cargos if niveis.get(n) == alvo]
            if not ns or any(n not in niveis for n in cargos):
                avisos.append(f'escopo por nível ({alvo}) não resolvido')
                ns = []
            b[2] = ns

    def monta(d, t, nb):
        nome = d['nome'] or cargo_nome_atual
        return {'nome': nome, 'bloco': t, 'nomeBloco': nb or '', 'questoes': 0, 'topicos': topicos(d['txt'])}

    comuns, por_cargo = [], {n: [] for n in cargos}
    for t, nb, escopo, ds in blocos:
        for d in ds:
            if not d['txt'].strip():
                continue   # título sem conteúdo (subtítulo de área logo depois do cargo)
            e = d.get('esc')
            if e and 'nomes' in e:
                base = list(cargos) if escopo is None else escopo
                alvo_n = sem_acento(e['nomes'])
                if re.match(r'NIVEL (SUPERIOR|MEDIO|INTERMEDIARIO|FUNDAMENTAL)$', alvo_n):
                    nv = 'superior' if 'SUPERIOR' in alvo_n else 'fundamental' if 'FUNDAMENTAL' in alvo_n else 'medio'
                    achados = [n for n in base if niveis.get(n) == nv] if all(n in niveis for n in base) else []
                else:
                    achados = [n for n in base if alvo_n in sem_acento(cargos[n])]
                    if not achados:
                        partes_n = [x.strip() for x in re.split(r',| E ', alvo_n) if len(x.strip()) >= 4]
                        por_parte = [[n for n in base if x in sem_acento(cargos[n])] for x in partes_n]
                        achados = sorted(set(n for l2 in por_parte for n in l2)) if partes_n and all(por_parte) else []
                if not achados or len(achados) == len(base):
                    avisos.append('escopo da disciplina não resolvido: ' + e['orig'][:90])
                    e = None
                else:
                    e = {e['modo']: achados}
            if e:
                base = list(cargos) if escopo is None else escopo
                alvo = [n for n in base if (n in e['so'] if 'so' in e else n not in e['menos'])]
                if not alvo or any(n not in cargos for n in e.get('so', e.get('menos', []))):
                    avisos.append('escopo da disciplina fora dos cargos da seção: ' + d['nome'][:60])
                for n in alvo:
                    if n in por_cargo:
                        cargo_nome_atual = cargos[n]
                        por_cargo[n].append(monta(d, t, nb))
                continue
            if escopo is None:
                cargo_nome_atual = 'Conhecimentos'
                comuns.append(monta(d, t, nb))
            else:
                for n in escopo:
                    if n in por_cargo:
                        cargo_nome_atual = cargos[n]
                        por_cargo[n].append(monta(d, t if t != 'basicos' or len(escopo) > 1 else t, nb))
    saida = {'dataProva': '', 'comuns': comuns, 'cargos': [{'cargo': cargos[n], 'disciplinas': por_cargo[n]} for n in sorted(cargos)]}
    vazios = [n for n in cargos if not por_cargo[n]]
    if vazios and not comuns:
        avisos.append(f'cargos sem conteúdo: {vazios[:8]}')
    elif len(vazios) > len(cargos) / 2 and len(cargos) > 1 and any(b[2] for b in blocos):
        avisos.append(f'mais da metade dos cargos sem conteúdo específico ({len(vazios)} de {len(cargos)})')
    todas = comuns + [d for c in saida['cargos'] for d in c['disciplinas']]
    nt = sum(len(d['topicos']) for d in todas)
    if not todas or nt < 10:
        avisos.append(f'poucos tópicos ({nt})')
    poucos = [d['nome'] for d in todas if len(d['topicos']) < 2 and len(' '.join(d['topicos'])) > 400]
    if poucos:
        avisos.append('disciplinas com texto longo sem divisão em tópicos: ' + '; '.join(poucos[:4]))
    longos = [d['nome'] for d in todas if len(d['nome']) > 110]
    if longos:
        avisos.append('nome de disciplina suspeito: ' + longos[0][:60])
    return saida, avisos


if __name__ == '__main__':
    for arq in sys.argv[1:]:
        s, av = ler(open(arq, encoding='utf-8', errors='replace').read())
        if s is None:
            print(arq, 'NÃO LIDO', av)
            continue
        todas = s['comuns'] + [d for c in s['cargos'] for d in c['disciplinas']]
        print(arq, 'cargos', len(s['cargos']), 'comuns', len(s['comuns']), 'disciplinas', len(todas), 'tópicos', sum(len(d['topicos']) for d in todas), 'avisos', av)
