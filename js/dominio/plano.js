// Montagem do plano de estudos do dia de hoje até a prova.
//
// Os próximos JANELA_FIXA dias ficam fixos (S.agenda), para o candidato poder se organizar;
// daí em diante o plano é uma previsão refeita a cada vez. Blocos de dias que já passaram e
// não foram marcados como feitos viram "atrasados": o candidato escolhe redistribuí-los
// (entram numa fila e ocupam até metade do tempo de cada dia) ou descartá-los.
import { ds, deISO, somarDias, diasEntre } from './datas.js';
import { excluidosPlano } from './exclusoes-plano.js?v=26';

export const REVISOES = [1, 7, 30];          // dias após o estudo
export const RETA_FINAL = 30;                // dias antes da prova
export const VESPERA_MAX_MIN = 180;          // véspera: no máximo 3 h, só revisão
export const JANELA_FIXA = 7;                // dias fixos a partir de hoje
export const ATRASO_MAX_FRACAO = 0.5;        // atrasados ocupam até metade do dia
const GUARDAR_DIAS = 28;                     // histórico da agenda

export const TIPOS = {
  teoria: 'Teoria + 10 questões',
  questoes: 'Questões + revisão',
  revisao: 'Revisão + questões',
  vespera: 'Revisão final (sem conteúdo novo)',
};

const ehEstudo = tipo => tipo === TIPOS.teoria || tipo === TIPOS.questoes;

// Horas disponíveis numa data: exceção da data ou padrão do dia da semana.
export function horasDoDia(S, dia) {
  const key = ds(dia);
  const HD = S.horasDia || {};
  return key in HD ? { h: HD[key], esp: true } : { h: S.horas[dia.getDay()] || 0, esp: false };
}

// Gera o plano. tops: listarTopicos(); h0: hoje (Date sem horas).
// opts.atrasados: fila de blocos atrasados a encaixar ({id, top, tipo, dur, de}).
export function gerarPlano(S, tops, h0, opts = {}) {
  const prova = S.prova ? deISO(S.prova) : null;
  const falta = prova ? diasEntre(h0, prova) : null;
  const reta = falta != null && falta <= RETA_FINAL;
  const n = prova ? Math.max(1, Math.min(falta + 1, 400)) : 28;
  const excluidos=excluidosPlano(S), ativos=tops.filter(t=>!excluidos.has(t.id));
  const porId = id => tops.find(t => t.id === id);
  const fila = (opts.atrasados || []).filter(a => porId(a.top)&&!excluidos.has(a.top)).map(a => ({ ...a }));
  const agenda = S.agenda || {};
  const hojeKey = ds(h0);
  const alloc = {};
  const est = {};   // estudos feitos + previstos no próprio plano (para as revisões)
  Object.entries(S.estudos || {}).forEach(([k, v]) => { est[k] = [...v]; });
  const dias = [];
  let filaAposJanela = null;   // o que sobrou da fila depois dos dias fixos

  for (let k = 0; k < n; k++) {
    if (k === JANELA_FIXA) filaAposJanela = fila.map(a => ({ ...a }));
    const dia = somarDias(h0, k);
    const key = ds(dia);
    const { h, esp } = horasDoDia(S, dia);
    let min = Math.round(h * 60);
    const blocos = [];
    let hora = 0;
    const info = { dia, key, blocos, esp, hoje: key === hojeKey, previsao: k >= JANELA_FIXA };
    const estudou = t => { (est[t.id] = est[t.id] || []); if (!est[t.id].includes(key)) est[t.id].push(key); };
    const add = (t, tipo, dur, extra = {}) => {
      let j = blocos.length, id;
      do { id = `${key}|${t.id}|${j++}`; } while (blocos.some(b => b.id === id)||(S.done||{})[id]);
      blocos.push({ id, t, tipo, dur, hora, ...extra });
      hora += dur; min -= dur;
      if (ehEstudo(tipo)) { alloc[t.id] = (alloc[t.id] || 0) + 1; estudou(t); }
    };

    if (prova && dia >= prova) { dias.push({ ...info, prova: +dia === +prova }); continue; }

    // Dia já fixado: usa os blocos guardados. Parcial = só os já feitos; o resto é refeito.
    const fixo = agenda[key];
    if (fixo) {
      fixo.blocos.forEach(b => {
        const t = porId(b.top);
        if (!t || excluidos.has(b.top)&&!(S.done||{})[b.id]) return;
        blocos.push({ ...b, t, hora });
        hora += b.dur; min -= b.dur;
        if (ehEstudo(b.tipo)) { alloc[t.id] = (alloc[t.id] || 0) + 1; estudou(t); }
      });
      if (!fixo.parcial) { dias.push({ ...info, fixo: true, vespera: blocos.some(b => b.tipo === TIPOS.vespera) }); continue; }
    }

    const ateProva = prova ? diasEntre(dia, prova) : null;

    // Véspera: só revisão leve dos tópicos de maior peso, já estudados.
    if (ateProva === 1) {
      min = Math.min(min, VESPERA_MAX_MIN - (Math.round(h * 60) - min));
      const estudados = ativos.filter(t => est[t.id] && est[t.id].length);
      const base = (estudados.length ? estudados : ativos).slice().sort((a, b) => (b.inc * b.d.q / b.d.top.length) - (a.inc * a.d.q / a.d.top.length));
      for (const t of base) {
        if (min < 30) break;
        add(t, TIPOS.vespera, 30);
      }
      dias.push({ ...info, vespera: true });
      continue;
    }

    const retaDia = ateProva != null && ateProva <= RETA_FINAL;

    // Revisões espaçadas.
    const rev = [];
    Object.entries(est).forEach(([id, dts]) => dts.forEach(x => {
      const dd = diasEntre(deISO(x), dia);
      if (REVISOES.includes(dd) && !excluidos.has(id) && !rev.includes(id)) rev.push(id);
    }));
    const maxRev = Math.floor(min / (retaDia ? 2 : 3) / 30);
    rev.slice(0, maxRev).forEach(id => { const t = porId(id); if (t && min >= 30) add(t, TIPOS.revisao, 30); });

    // Atrasados: até metade do tempo do dia, para o conteúdo novo continuar andando.
    let limA = Math.floor(min * ATRASO_MAX_FRACAO / 30) * 30;
    while (fila.length && limA >= 30 && min >= 30) {
      const a = fila.shift();
      const dur = Math.min(a.dur, limA, min);
      add(porId(a.top), a.tipo, dur, { de: a.de, origem: a.id });
      limA -= dur;
      if (dur < a.dur) fila.unshift({ ...a, id: a.id + '~' + dur, dur: a.dur - dur }); // o resto vai para o dia seguinte
    }

    // Estudo novo: maior prioridade, descontando o que já foi alocado.
    while (min >= 30) {
      const dur = min >= 60 ? 60 : 30;
      let best = null, bv = -1;
      ativos.forEach(t => { const v = t.prio / (1 + (alloc[t.id] || 0)); if (v > bv) { bv = v; best = t; } });
      if (!best) break;
      add(best, retaDia || best.p >= 0.6 ? TIPOS.questoes : TIPOS.teoria, dur);
    }
    dias.push(info);
  }
  if (!filaAposJanela) filaAposJanela = fila.map(a => ({ ...a }));
  return { dias, tops, falta, reta, semanas: Math.ceil(dias.length / 7), filaAposJanela };
}

// Fixa os próximos dias ainda não fixados. Tira da fila os atrasados que entraram neles.
// Devolve true se mudou algo (para salvar).
export function congelar(S, plano, h0, janela = JANELA_FIXA) {
  S.agenda = S.agenda || {};
  let mudou = false;
  plano.dias.slice(0, janela).forEach(d => {
    if (d.prova) return;
    const atual = S.agenda[d.key];
    if (atual && !atual.parcial) return;
    S.agenda[d.key] = {
      blocos: d.blocos.map(b => {
        const o = { id: b.id, top: b.t.id, tipo: b.tipo, dur: b.dur };
        if (b.de) o.de = b.de;
        if (b.origem) o.origem = b.origem;
        return o;
      }),
    };
    mudou = true;
  });
  // A fila passa a ser o que não coube nos dias fixos (inclui restos de blocos divididos).
  const nova = (plano.filaAposJanela || []).map(({ id, top, tipo, dur, de }) => ({ id, top, tipo, dur, de }));
  if (JSON.stringify(nova) !== JSON.stringify(S.fila || [])) { S.fila = nova; mudou = true; }
  const lim = ds(somarDias(h0, -GUARDAR_DIAS));
  for (const k of Object.keys(S.agenda)) if (k < lim) { delete S.agenda[k]; mudou = true; }
  for (const k of Object.keys(S.remanejados || {})) if (k.slice(0, 10) < lim) { delete S.remanejados[k]; mudou = true; }
  return mudou;
}

// Desfaz a parte fixa a partir de hoje (ao mudar edital, horas, foco ou autoavaliação).
// Mantém o que já foi feito hoje e devolve à fila os atrasados que estavam encaixados.
export function liberarFuturo(S, h0) {
  const hk = ds(h0);
  const devolver = [], excluidos=excluidosPlano(S);
  for (const k of Object.keys(S.agenda || {})) {
    if (k < hk) continue;
    const a = S.agenda[k];
    const feito = b => (S.done || {})[b.id];
    a.blocos.forEach(b => { if (b.origem && !feito(b) && !excluidos.has(b.top)) devolver.push({ id: b.origem, top: b.top, tipo: b.tipo, dur: b.dur, de: b.de }); });
    const feitos = a.blocos.filter(feito);
    if (feitos.length) S.agenda[k] = { parcial: true, blocos: feitos };
    else delete S.agenda[k];
  }
  const ids = new Set(devolver.map(f => f.id));
  S.fila = [...devolver, ...(S.fila || []).filter(f => !ids.has(f.id)&&!excluidos.has(f.top))];
}

// Blocos de dias anteriores não feitos, ainda não redistribuídos nem descartados.
export function listarAtrasados(S, tops, h0) {
  const hk = ds(h0);
  const out = [], excluidos=excluidosPlano(S);
  Object.keys(S.agenda || {}).filter(k => k < hk).sort().forEach(k => S.agenda[k].blocos.forEach(b => {
    if ((S.done || {})[b.id] || (S.remanejados || {})[b.id] || excluidos.has(b.top) || b.tipo === TIPOS.vespera) return;
    const t = tops.find(x => x.id === b.top);
    if (t) out.push({ ...b, t, data: k });
  }));
  return out;
}

// Põe os atrasados na fila (mais prioritários primeiro) e refaz os próximos dias.
export function redistribuirAtrasados(S, tops, h0) {
  const pend = listarAtrasados(S, tops, h0);
  if (!pend.length) return 0;
  S.remanejados = S.remanejados || {};
  pend.forEach(b => { S.remanejados[b.id] = 'redistribuido'; });
  liberarFuturo(S, h0);
  const novos = pend.sort((a, b) => b.t.prio - a.t.prio).map(b => ({
    id: b.id, top: b.top, dur: b.dur, de: b.de || b.data,
    tipo: b.tipo === TIPOS.revisao ? TIPOS.revisao : (b.t.p >= 0.6 ? TIPOS.questoes : TIPOS.teoria),
  }));
  const ids = new Set(novos.map(f => f.id));
  S.fila = [...novos, ...(S.fila || []).filter(f => !ids.has(f.id))];
  congelar(S, gerarPlano(S, tops, h0, { atrasados: S.fila }), h0);
  return pend.length;
}

export function descartarAtrasados(S, tops, h0) {
  const pend = listarAtrasados(S, tops, h0);
  S.remanejados = S.remanejados || {};
  pend.forEach(b => { S.remanejados[b.id] = 'descartado'; });
  return pend.length;
}

export function semana(plano, idx) {
  return plano.dias.slice(idx * 7, idx * 7 + 7);
}

export function minutos(dias) {
  return dias.reduce((a, d) => a + d.blocos.reduce((x, b) => x + b.dur, 0), 0);
}
