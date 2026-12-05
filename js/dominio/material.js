// Material de estudo: leitura do índice de um curso e associação aula -> tópicos.
import { nrm } from './edital.js';

const STOP = new Set(['aula', 'aulas', 'parte', 'introducao', 'nocoes', 'nocao', 'conceitos', 'conceito', 'geral', 'gerais', 'teoria', 'questoes', 'comentadas', 'sobre', 'entre', 'para', 'pela', 'pelo', 'como', 'mais', 'demais', 'outros', 'outras', 'direito', 'lingua', 'basicos', 'basico', 'completo', 'resumo', 'modulo']);

// Radicais simples: sem plural, sem palavras vazias, 6 primeiras letras.
export function radicais(x) {
  return new Set(nrm(x).split(/[^a-z0-9]+/)
    .map(w => w.length > 3 ? w.replace(/s$/, '') : w)
    .filter(w => w.length >= 3 && !STOP.has(w) && !/^(lei|dos|das|del)$/.test(w))
    .map(w => w.slice(0, 6)));
}

// Sugere até 3 tópicos para uma aula, pesando palavras raras (tipo TF-IDF).
export function sugerirTopicos(titulo, tops, disc) {
  const A = radicais(titulo);
  const cand = tops.filter(t => !disc || t.d.nome === disc).map(t => ({ id: t.id, R: radicais(t.t.nome) }));
  const N = cand.length || 1;
  const df = {};
  cand.forEach(c => c.R.forEach(w => { df[w] = (df[w] || 0) + 1; }));
  const out = cand.map(c => {
    let sc = 0;
    c.R.forEach(w => { if (A.has(w) && df[w] <= Math.max(1, N / 3)) sc += Math.log(1 + N / df[w]); });
    return [sc / Math.sqrt(c.R.size || 1), c.id];
  }).filter(x => x[0] > 0).sort((a, b) => b[0] - a[0]);
  return out.filter(x => x[0] >= out[0][0] * 0.6).slice(0, 3).map(x => x[1]);
}

const LIXO = /^(baixar|download|assistir|abrir|acessar)\b|^(pdf|v[ií]deos?|livro digital|resumos?|slides?|mapas? mentais?|quest[õo]es comentadas|conclu[ií]da|n[ãa]o iniciada|em andamento|\d+\s*%|\d+\s*(min|h).*|ver mais)$/i;

// Lê o índice colado: uma aula por linha, link opcional; descarta botões e status.
export function lerIndice(txt, linkCurso, novoId) {
  const aulas = [];
  String(txt || '').split('\n').forEach(l => {
    l = l.trim();
    if (l.length < 4) return;
    const m = l.match(/https:\/\/\S+/);
    const t = l.replace(/https?:\/\/\S+/g, '').replace(/\s+/g, ' ').trim().replace(/[-–:|]\s*$/, '').trim();
    if (!t || LIXO.test(t)) return;
    aulas.push({ id: novoId(), titulo: t.slice(0, 200), link: m ? m[0] : (/^https:\/\//.test(linkCurso || '') ? linkCurso : ''), tops: [] });
  });
  return aulas;
}

// Próxima aula a estudar de um tópico (a primeira não marcada como estudada).
export function proxAula(S, id) {
  const l = [];
  (S.materiais || []).forEach(m => m.aulas.forEach(a => { if (a.tops.includes(id)) l.push(a); }));
  return l.find(a => !(S.aulaFeita || {})[a.id]) || l[0] || null;
}

export function acharAula(S, id) {
  for (const m of S.materiais || []) for (const a of m.aulas) if (a.id === id) return a;
  return null;
}
