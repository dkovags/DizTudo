// Provas reais: gabaritos, incidência, pareamento caderno/gabarito e itens para treino.
import { nrm } from './edital.js';

export const MIN_ITENS_INCIDENCIA = 30;

const palavras = s => new Set(nrm(s).split(/[^a-z0-9]+/).filter(w => w.length > 3));
export function similaridade(a, b) {
  const A = palavras(a), B = palavras(b);
  let n = 0;
  A.forEach(w => { if (B.has(w)) n++; });
  return n;
}

// Gabarito tem a palavra no começo, não tem "julgue" e tem muitos C/E soltos.
export function ehGabarito(t) {
  return /gabarito/i.test(t.slice(0, 4000)) && !/julgue/i.test(t) && ((t.match(/(^|\s)[CE](?=\s|$)/g) || []).length >= 20);
}

export function cargoDe(t) {
  const m = t.match(/cargo\s*\d*\s*[:–-]\s*([^\n]{3,160})/i);
  return m ? m[1].trim() : '';
}

// Lê gabaritos do Cebraspe ("Item 1 2 3 ... Gabarito C E X ...") ou "12 C".
export function parseGabarito(t) {
  const tk = t.replace(/ /g, ' ').split(/\s+/);
  const out = {};
  for (let i = 0; i < tk.length; i++) {
    if (!/^ite(m|ns)$/i.test(tk[i])) continue;
    const ns = [];
    let j = i + 1;
    while (j < tk.length && /^\d{1,3}$/.test(tk[j])) ns.push(+tk[j++]);
    if (!ns.length || !/^gabarito$/i.test(tk[j] || '')) continue;
    j++;
    const rs = [];
    while (j < tk.length && rs.length < ns.length && /^(C|E|X|\*|ANULADO|NULO)$/i.test(tk[j])) rs.push(tk[j++].toUpperCase());
    ns.forEach((n, k) => { const r = rs[k]; if (r) out[n] = r === 'C' || r === 'E' ? r : 'X'; });
    i = j - 1;
  }
  if (Object.keys(out).length < 20) {
    const re = /(?:^|\s)(\d{1,3})\s*[-–:.]?\s*(C|E|X)(?=\s|$)/g;
    let m;
    while ((m = re.exec(t))) out[+m[1]] = m[2];
  }
  return out;
}

// Contagem de itens por tópico; null enquanto houver poucos itens classificados.
export function incidencia(P) {
  const c = {};
  let tot = 0, np = 0;
  P.forEach(p => {
    if (p.tipo !== 'prova') return;
    np++;
    p.itens.forEach(it => { if (it.top) { c[it.top] = (c[it.top] || 0) + 1; tot++; } });
  });
  return tot >= MIN_ITENS_INCIDENCIA ? { c, tot, np } : null;
}

// Associa gabaritos soltos aos cadernos sem gabarito, pelo cargo.
export function parear(P) {
  P.filter(g => g.tipo === 'gab' && !P.some(p => p.gab === g.id)).forEach(g => {
    const cand = P.filter(p => p.tipo === 'prova' && !p.gab);
    if (!cand.length) return;
    let best = null, bs = -1;
    cand.forEach(p => { const s = similaridade(p.cargo + ' ' + p.orgao + ' ' + p.ano, g.cargo + ' ' + g.nome); if (s > bs) { bs = s; best = p; } });
    if (best && (bs > 0 || cand.length === 1)) best.gab = g.id;
  });
}

// Itens reais de um tópico com gabarito definitivo (anulados fora), embaralhados.
export function itensReais(P, id, aleatorio = Math.random) {
  const out = [];
  P.forEach(p => {
    if (p.tipo !== 'prova' || !p.gab) return;
    const g = P.find(x => x.id === p.gab);
    if (!g) return;
    p.itens.forEach(it => {
      if (it.top !== id) return;
      const r = g.resp[it.n];
      if (r !== 'C' && r !== 'E') return;
      out.push({ enunciado: it.texto, base: p.bases[it.base] || '', gabarito: r, tipo: 'CE', alternativas: [], fundamentacao: '', comentario: 'Gabarito definitivo da banca.', top: id, real: true, origem: 'Prova real – ' + [p.orgao, p.ano, p.cargo].filter(Boolean).join(' – ') + ' – item ' + it.n });
    });
  });
  for (let i = out.length - 1; i > 0; i--) { const j = Math.floor(aleatorio() * (i + 1)); [out[i], out[j]] = [out[j], out[i]]; }
  return out;
}

// Divide as páginas de um caderno em trechos de até ~12 mil caracteres.
export function dividirEmTrechos(pages, limite = 12000) {
  const ch = [];
  let cur = '';
  pages.forEach(p => { if (cur && cur.length + p.length > limite) { ch.push(cur); cur = ''; } cur += p + '\n'; });
  if (cur.trim()) ch.push(cur);
  return ch;
}

export function novaProva(id, nome) {
  return { id, tipo: 'prova', nome, orgao: '', cargo: '', ano: '', itens: [], bases: {}, gab: null, _ultimaBase: '', _bi: 0 };
}

// Incorpora a resposta da IA para um trecho do caderno.
export function incorporarTrecho(pr, r, tops) {
  if (!r) return;
  if (r.meta) {
    pr.orgao = pr.orgao || String(r.meta.orgao || '');
    pr.cargo = pr.cargo || String(r.meta.cargo || '');
    pr.ano = pr.ano || String(r.meta.ano || '');
  }
  const map = {};
  (r.bases || []).forEach(b => { if (!b || !b.texto) return; const id = 'b' + (pr._bi++); map[b.id] = id; pr.bases[id] = String(b.texto).slice(0, 4000); });
  (r.itens || []).forEach(it => {
    const n = parseInt(it && it.n);
    if (!n || !it.texto || pr.itens.some(x => x.n === n)) return;
    let base = map[it.base] || '';
    if (base) pr._ultimaBase = base; else base = pr._ultimaBase;
    const ti = /^t\d+$/.test(it.top || '') ? tops[+it.top.slice(1)] : null;
    pr.itens.push({ n, texto: String(it.texto).slice(0, 2000), base, top: ti ? ti.id : '' });
  });
}

export function finalizarProva(pr) {
  pr.itens.sort((a, b) => a.n - b.n);
  delete pr._ultimaBase;
  delete pr._bi;
  return pr;
}

// Edital longo: cabeçalho + trecho a partir do conteúdo programático.
export function trechoEdital(txt) {
  if (txt.length <= 90000) return txt;
  const re = /(anexo[^\n]{0,40}conte[úu]do|conte[úu]dos?\s+program[áa]tic|objetos?\s+de\s+avalia[çc][ãa]o)/gi;
  let m, ini = -1, first = -1;
  while ((m = re.exec(txt))) { if (first < 0) first = m.index; if (m.index > txt.length * 0.25) { ini = m.index; break; } }
  if (ini < 0) ini = first < 0 ? 0 : first;
  return txt.slice(0, 6000) + '\n[…]\n' + txt.slice(ini, ini + 80000);
}
