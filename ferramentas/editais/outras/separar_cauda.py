"""uso: FINAL=<pasta final em map/> python3 separar_cauda.py – depois da ligação, separa a cauda de uma matéria de cargo
que é conteúdo específico do cargo colado nela ("... sequências. Técnico em Informática Conhecimentos Específicos:
Arquitetura ..."). Vale quando a matéria tem nome conhecido e, a partir de um tópico, ao menos 5 tópicos seguidos (e 80%
do resto) são de outras matérias que não a dela nem as vizinhas. A cauda vira "Conhecimentos Específicos" no mesmo cargo.
Só mexe em matérias de cargo (as comuns ficam para a conferência final)."""
import os, sys, json, glob, collections
sys.path.insert(0, '/home/claude/editais/map'); os.environ.setdefault('LISTA', '/dev/null')
import fluxo as F
FINAL = '/home/claude/editais/map/' + os.environ['FINAL'] + '/'

def fora(t, perto):
    return isinstance(t, dict) and t['assuntos'] and all(a['disciplina'] not in perto for a in t['assuntos'])

def disc(ts):
    c = collections.Counter(a['disciplina'] for t in ts if isinstance(t, dict) for a in t['assuntos'][:1])
    m = c.most_common(1)
    return m[0][0] if m and m[0][1] >= 0.5 * max(1, len(ts)) else ''

n = 0
for f in sorted(glob.glob(FINAL + '*.json')):
    s = json.load(open(f)); mudou = False
    for c in s['cargos']:
        novas = []
        for d in c['disciplinas']:
            ex = F.disc_exata(d['nome']); ts = d['topicos']
            if ex and len(ts) >= 6:
                perto = {ex, *F.VIZ.get(ex, [])} | {k for k, v in F.VIZ.items() if ex in v}
                for k in range(1, len(ts) - 4):
                    resto = ts[k:]
                    if all(fora(t, perto) for t in resto[:5]) and sum(fora(t, perto) for t in resto) >= 0.8 * len(resto):
                        d['topicos'] = ts[:k]; d['disciplina'] = ex
                        esp = next((x for x in c['disciplinas'] + novas if x['nome'] == 'Conhecimentos Específicos'), None)
                        if esp: esp['topicos'] = esp['topicos'] + resto; esp['disciplina'] = disc(esp['topicos'])
                        else: novas.append({'nome': 'Conhecimentos Específicos', 'bloco': 'especificos', 'nomeBloco': '', 'questoes': 0, 'topicos': resto, 'disciplina': disc(resto)})
                        mudou = True; n += 1
                        break
        c['disciplinas'] += novas
        # primeiro bloco do cargo sem título que é, na verdade, Língua Portuguesa ou Matemática (o cargo abre e a matéria
        # vem sem nome): leva o nome da matéria
        if c['disciplinas'] and c['disciplinas'][0]['nome'] == 'Conhecimentos Específicos' and c['disciplinas'][0].get('disciplina') in ('por', 'mat'):
            d0 = c['disciplinas'][0]
            if not any(F.disc_exata(x['nome']) == d0['disciplina'] for x in c['disciplinas'][1:] + s['comuns']):
                d0['nome'] = F.D[d0['disciplina']]['nome']; mudou = True
    if mudou: json.dump(s, open(f, 'w'), ensure_ascii=False, separators=(',', ':'))
print('caudas separadas:', n)
