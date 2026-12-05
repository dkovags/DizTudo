// Domínio estimado e prioridade de cada tópico.
import { tid } from './edital.js';

// Sem respostas, o domínio vem da autoavaliação da disciplina (1 a 5).
export const dominioInicial = auto => 0.15 + 0.15 * (auto - 1);

export function dominio(S, d, t) {
  const p = S.prof[tid(d, t)];
  return p ? p.p : dominioInicial(d.auto);
}

export const FORMULAS = {
  fraco: 'Foco no que você sabe menos: prioridade = √(peso × incidência) × (1 − domínio)² × esforço. Tópicos fracos sobem mesmo com peso menor.',
  equilibrio: 'Equilíbrio: prioridade = peso × incidência × (1 − domínio) × esforço.',
  cai: 'Foco no que mais cai: prioridade = peso × incidência × √(1 − domínio) × esforço. Tópicos de maior peso ficam no topo mesmo quando você já vai bem neles.',
};

export function calcularPrioridade(foco, peso, inc, p, esf) {
  if (foco === 'cai') return peso * inc * Math.sqrt(1 - p) * esf;
  if (foco === 'equilibrio') return peso * inc * (1 - p) * esf;
  return Math.sqrt(peso * inc) * Math.pow(1 - p, 2) * esf; // 'fraco' (padrão)
}

// Lista todos os tópicos do edital com domínio, incidência e prioridade.
// incid: resultado de incidencia() das provas reais, ou null.
export function listarTopicos(S, incid) {
  const a = [];
  const nt = S.disc.reduce((n, d) => n + d.top.length, 0);
  const comAula = new Set();
  (S.materiais || []).forEach(m => m.aulas.forEach(au => au.tops.forEach(x => comAula.add(x))));
  S.disc.forEach((d, i) => d.top.forEach(t => {
    const id = tid(d, t);
    const p = dominio(S, d, t);
    const peso = d.q / d.top.length;
    const esf = (d.material || comAula.has(id)) ? 1 : 1.25;
    const inc = incid ? Math.min(2.5, Math.max(0.5, ((incid.c[id] || 0) / incid.tot) * nt)) : t.inc;
    a.push({ d, t, i, id, p, inc, prio: calcularPrioridade(S.foco || 'fraco', peso, inc, p, esf) });
  }));
  return a;
}
