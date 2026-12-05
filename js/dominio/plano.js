// Montagem do plano de estudos do dia de hoje até a prova.
import { ds, deISO, somarDias, diasEntre } from './datas.js';

export const REVISOES = [1, 7, 30];          // dias após o estudo
export const RETA_FINAL = 30;                // dias antes da prova
export const VESPERA_MAX_MIN = 180;          // véspera: no máximo 3 h, só revisão

export const TIPOS = {
  teoria: 'Teoria + 10 questões',
  questoes: 'Questões + revisão',
  revisao: 'Revisão + questões',
  vespera: 'Revisão final (sem conteúdo novo)',
};

// Horas disponíveis numa data: exceção da data ou padrão do dia da semana.
export function horasDoDia(S, dia) {
  const key = ds(dia);
  const HD = S.horasDia || {};
  return key in HD ? { h: HD[key], esp: true } : { h: S.horas[dia.getDay()] || 0, esp: false };
}

// Gera o plano. tops: listarTopicos(); h0: hoje (Date sem horas).
export function gerarPlano(S, tops, h0) {
  const prova = S.prova ? deISO(S.prova) : null;
  const falta = prova ? diasEntre(h0, prova) : null;
  const reta = falta != null && falta <= RETA_FINAL;
  const n = prova ? Math.max(1, Math.min(falta + 1, 400)) : 28;
  const alloc = {};
  const est = {};   // estudos feitos + previstos no próprio plano (para as revisões)
  Object.entries(S.estudos || {}).forEach(([k, v]) => { est[k] = [...v]; });
  const dias = [];

  for (let k = 0; k < n; k++) {
    const dia = somarDias(h0, k);
    const key = ds(dia);
    const { h, esp } = horasDoDia(S, dia);
    let min = Math.round(h * 60);
    const blocos = [];
    let hora = 0;

    if (prova && dia >= prova) { dias.push({ dia, key, blocos, esp, prova: +dia === +prova }); continue; }

    const ateProva = prova ? diasEntre(dia, prova) : null;

    // Véspera: só revisão leve dos tópicos de maior peso, já estudados.
    if (ateProva === 1) {
      min = Math.min(min, VESPERA_MAX_MIN);
      const estudados = tops.filter(t => est[t.id] && est[t.id].length);
      const base = (estudados.length ? estudados : tops).slice().sort((a, b) => (b.inc * b.d.q / b.d.top.length) - (a.inc * a.d.q / a.d.top.length));
      for (const t of base) {
        if (min < 30) break;
        blocos.push({ t, tipo: TIPOS.vespera, dur: 30, hora });
        hora += 30; min -= 30;
      }
      dias.push({ dia, key, blocos, esp, vespera: true });
      continue;
    }

    const retaDia = ateProva != null && ateProva <= RETA_FINAL;

    // Revisões espaçadas.
    const rev = [];
    Object.entries(est).forEach(([id, dts]) => dts.forEach(x => {
      const dd = diasEntre(deISO(x), dia);
      if (REVISOES.includes(dd) && !rev.includes(id)) rev.push(id);
    }));
    const maxRev = Math.floor(min / (retaDia ? 2 : 3) / 30);
    rev.slice(0, maxRev).forEach(id => {
      const t = tops.find(x => x.id === id);
      if (!t) return;
      blocos.push({ t, tipo: TIPOS.revisao, dur: 30, hora });
      hora += 30; min -= 30;
    });

    // Estudo novo: maior prioridade, descontando o que já foi alocado.
    while (min >= 30) {
      const dur = min >= 60 ? 60 : 30;
      let best = null, bv = -1;
      tops.forEach(t => { const v = t.prio / (1 + (alloc[t.id] || 0)); if (v > bv) { bv = v; best = t; } });
      if (!best) break;
      alloc[best.id] = (alloc[best.id] || 0) + 1;
      blocos.push({ t: best, tipo: retaDia || best.p >= 0.6 ? TIPOS.questoes : TIPOS.teoria, dur, hora });
      hora += dur; min -= dur;
      (est[best.id] = est[best.id] || []);
      if (!est[best.id].includes(key)) est[best.id].push(key);
    }
    dias.push({ dia, key, blocos, esp });
  }
  return { dias, tops, falta, reta, semanas: Math.ceil(dias.length / 7) };
}

export function semana(plano, idx) {
  return plano.dias.slice(idx * 7, idx * 7 + 7);
}

export function minutos(dias) {
  return dias.reduce((a, d) => a + d.blocos.reduce((x, b) => x + b.dur, 0), 0);
}
