// Aba 3: plano até a prova, por semana, com semana fixa, atrasados e impressão.
import { $, esc, pct, num, cor, DIAS, linkSeguro } from './util.js';
import { gerarPlano, congelar, semana, minutos, listarAtrasados, redistribuirAtrasados, descartarAtrasados, ATRASO_MAX_FRACAO } from '../dominio/plano.js';
import { FORMULAS } from '../dominio/prioridade.js';
import { BANCAS } from '../dominio/bancas.js';
import { hoje, isoParaBR, deISO } from '../dominio/datas.js';
import { proxAula } from '../dominio/material.js';

let semIdx = 0;

const dm = d => `${d.getDate()}/${d.getMonth() + 1}`;

// Plano de hoje até a prova, com os próximos dias fixados (e salvos se for a primeira vez).
function planoAtual(ctx) {
  const h0 = hoje();
  const P = gerarPlano(ctx.S, ctx.topicos(), h0, { atrasados: ctx.S.fila });
  if (congelar(ctx.S, P, h0)) ctx.salvar();
  return P;
}

function blocoHTML(S, d, b, j) {
  const au = proxAula(S, b.t.id);
  const mat = au ? `<br><span class="k">Material: ${linkSeguro(au.link) ? `<a href="${esc(au.link)}" target="_blank" rel="noopener">${esc(au.titulo)}</a>` : esc(au.titulo)}</span>` : '';
  const atr = b.de ? `<span class="atr">Atrasado de ${dm(deISO(b.de))}</span> · ` : '';
  return `<div class="blk"><span class="t" title="Ordem do bloco no dia">${j + 1}º</span><span><span class="dot" style="background:${cor(b.t.i)}"></span>${esc(b.t.t.nome)}<br><span class="k">${atr}${b.tipo} · ${b.dur} min</span>${mat}</span><input type="checkbox" data-done="${esc(b.id)}" data-top="${esc(b.t.id)}" data-day="${d.key}" ${S.done[b.id] ? 'checked' : ''} aria-label="Concluído"></div>`;
}

function diaHTML(S, d) {
  const marcas = (d.hoje ? '<span class="hoje">Hoje</span>' : '')
    + (d.esp ? ' <span class="small mute" style="font-weight:400">horário especial</span>' : '')
    + (d.previsao ? ' <span class="small mute" style="font-weight:400">previsão</span>' : '');
  const aviso = d.prova ? '<p class="no">Dia da prova</p>'
    : d.vespera ? '<p class="small mute">Véspera: só revisão leve dos tópicos de maior peso, sem conteúdo novo. Descanse à noite.</p>' : '';
  const corpo = d.blocos.length ? d.blocos.map((b, j) => blocoHTML(S, d, b, j)).join('') : (d.prova ? '' : '<p class="small mute">Sem horas disponíveis.</p>');
  return `<div class="day${d.vespera ? ' vespera' : ''}${d.previsao ? ' previsao' : ''}"><h3>${DIAS[d.dia.getDay()]} ${dm(d.dia)}${marcas}</h3>${aviso}${corpo}</div>`;
}

function rAtrasos(ctx, tops) {
  const S = ctx.S;
  const pend = listarAtrasados(S, tops, hoje());
  const box = $('atrasos');
  const fila = (S.fila || []).length;
  if (!pend.length && !fila) { box.hidden = true; return pend; }
  box.hidden = false;
  let html = '';
  if (pend.length) {
    const h = pend.reduce((a, b) => a + b.dur, 0) / 60;
    const nomes = [...new Set(pend.map(b => b.t.t.nome))];
    const desde = pend.map(b => b.data).sort()[0];
    html += `<p><b>${pend.length} ${pend.length > 1 ? 'blocos atrasados' : 'bloco atrasado'}</b> (${num(h)} h) desde ${isoParaBR(desde)}: ${nomes.slice(0, 5).map(esc).join(', ')}${nomes.length > 5 ? ` e mais ${nomes.length - 5}` : ''}.</p>
      <p class="small mute">Redistribuir põe esses blocos nos próximos dias, a partir de hoje, sem passar de ${Math.round(ATRASO_MAX_FRACAO * 100)}% do tempo de cada dia, para o conteúdo novo continuar andando. Os mais prioritários entram primeiro.</p>
      <div class="row"><button class="btn red" type="button" id="redistribuir">Redistribuir nos próximos dias</button><button class="btn alt" type="button" id="descartar">Descartar</button></div>`;
  }
  if (fila) html += `<p class="small mute"${pend.length ? ' style="margin-top:10px"' : ''}>${fila} ${fila > 1 ? 'blocos atrasados ainda esperam' : 'bloco atrasado ainda espera'} vaga; ${fila > 1 ? 'entram' : 'entra'} nos dias seguintes, conforme o tempo livre.</p>`;
  box.innerHTML = html;
  return pend;
}

export function montar(ctx) {
  $('semAnt').addEventListener('click', () => { semIdx--; render(ctx); });
  $('semProx').addEventListener('click', () => { semIdx++; render(ctx); });
  $('foco').addEventListener('change', () => { ctx.S.foco = $('foco').value; ctx.replanejar(); render(ctx); });
  $('recalc').addEventListener('click', () => {
    ctx.replanejar(); semIdx = 0; render(ctx);
    $('recalcMsg').textContent = 'Próximos 7 dias recalculados com as prioridades de hoje. O que você já fez hoje foi mantido.';
  });
  $('atrasos').addEventListener('click', e => {
    const b = e.target.closest('button');
    if (!b) return;
    const tops = ctx.topicos();
    if (b.id === 'redistribuir') { redistribuirAtrasados(ctx.S, tops, hoje()); semIdx = 0; }
    if (b.id === 'descartar') {
      if (!b.dataset.c) { b.dataset.c = 1; b.textContent = 'Confirmar descarte'; return; }
      descartarAtrasados(ctx.S, tops, hoje());
    }
    ctx.salvar(); render(ctx);
  });
  $('semana').addEventListener('change', e => {
    const id = e.target.dataset.done;
    if (!id) return;
    const S = ctx.S, top = e.target.dataset.top, day = e.target.dataset.day;
    if (e.target.checked) {
      S.done[id] = 1;
      (S.estudos[top] = S.estudos[top] || []);
      if (!S.estudos[top].includes(day)) S.estudos[top].push(day);
    } else {
      delete S.done[id];
      if (S.estudos[top]) S.estudos[top] = S.estudos[top].filter(x => x !== day);
    }
    ctx.salvar();
  });
  $('imprimir').addEventListener('click', () => {
    const S = ctx.S, vis = semana(planoAtual(ctx), semIdx);
    const f = d => d.dia.toLocaleDateString('pt-BR');
    $('printTit').innerHTML = `<h2>Plataforma DizTudo – plano de estudos</h2><p>${esc(S.cargo || '')} · ${esc(BANCAS[S.banca].nome)}${S.prova ? ' · prova em ' + isoParaBR(S.prova) : ''}</p><p>Semana de ${f(vis[0])} a ${f(vis[vis.length - 1])} · gerado em ${new Date().toLocaleDateString('pt-BR')} · ${esc(FORMULAS[S.foco || 'fraco'].split(':')[0])}</p>`;
    if (ctx.modo === 'prototipo') { $('impMsg').textContent = 'Aqui no Claude a impressão é bloqueada. Abra o DizTudo no portal (pessoal.kovags.com/diztudo) e use este botão lá.'; return; }
    try { window.print(); } catch (e) { $('impMsg').textContent = 'O navegador não permitiu abrir a impressão. Use Ctrl+P (ou Compartilhar > Imprimir no celular).'; }
  });
}

export function render(ctx) {
  const S = ctx.S;
  const P = planoAtual(ctx);
  semIdx = Math.max(0, Math.min(semIdx, P.semanas - 1));
  const vis = semana(P, semIdx);
  const pend = rAtrasos(ctx, P.tops);
  const mediaDom = P.tops.reduce((a, t) => a + t.p, 0) / Math.max(1, P.tops.length);
  $('kpis').innerHTML = `<div><b>${P.falta != null ? P.falta : '–'}</b>dias até a prova</div><div><b>${P.semanas}</b>semanas planejadas</div><div><b>${num(minutos(vis) / 60)}h</b>nesta semana</div>${pend.length ? `<div><b>${pend.length}</b>${pend.length > 1 ? 'blocos atrasados' : 'bloco atrasado'}</div>` : ''}<div><b>${P.tops.length}</b>tópicos no edital</div><div><b>${pct(mediaDom)}</b>domínio médio estimado</div>`;
  $('foco').value = S.foco || 'fraco';
  $('formula').textContent = FORMULAS[S.foco || 'fraco'];
  const I = ctx.incid();
  $('incSrc').textContent = I ? `Incidência calculada a partir de ${I.tot} itens classificados de ${I.np} provas reais.` : 'Incidência estimada pelos asteriscos do edital. Importe provas reais na aba Provas para calcular a incidência de verdade.';
  $('fase').textContent = (P.reta ? 'Fase: reta final – mais revisões e questões, menos teoria nova.' : 'Fase: construção de base – teoria seguida de questões, com revisões em 1, 7 e 30 dias.') + ' A véspera da prova é só revisão.'
    + (Object.keys(S.prof).length ? '' : ' Enquanto você não responde questões, o domínio vem da autoavaliação da aba Perfil; ajuste-a para o plano refletir o que você sabe menos.');
  $('semLabel').textContent = vis.length ? `Semana ${semIdx + 1} de ${P.semanas} · ${dm(vis[0].dia)} a ${dm(vis[vis.length - 1].dia)}` : '';
  $('semAnt').disabled = semIdx <= 0;
  $('semProx').disabled = semIdx >= P.semanas - 1;
  $('semNota').textContent = S.prova ? '' : 'Informe a data da prova na aba Edital para o plano ir até ela. Sem data, mostro 4 semanas.';
  $('semana').innerHTML = vis.map(d => diaHTML(S, d)).join('');
  $('prioBody').innerHTML = [...P.tops].sort((a, b) => b.prio - a.prio).map(t => `<tr><td>${esc(t.t.nome)}${t.inc > 1.2 ? ' <span class="small mute">alta incidência</span>' : ''}</td><td><span class="dot" style="background:${cor(t.i)}"></span>${esc(t.d.nome)}</td><td class="n">${pct(t.p)}</td><td class="n">${t.prio.toFixed(2)}</td></tr>`).join('');
}
