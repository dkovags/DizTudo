// Aba 3: plano até a prova, por semana, com impressão.
import { $, esc, pct, num, cor, DIAS, linkSeguro } from './util.js';
import { gerarPlano, semana, minutos } from '../dominio/plano.js';
import { FORMULAS } from '../dominio/prioridade.js';
import { BANCAS } from '../dominio/bancas.js';
import { hoje, isoParaBR } from '../dominio/datas.js';
import { proxAula } from '../dominio/material.js';

let semIdx = 0;

const dm = d => `${d.dia.getDate()}/${d.dia.getMonth() + 1}`;

function blocoHTML(S, d, b, j) {
  const id = d.key + '|' + b.t.id + '|' + j;
  const au = proxAula(S, b.t.id);
  const mat = au ? `<br><span class="k">Material: ${linkSeguro(au.link) ? `<a href="${esc(au.link)}" target="_blank" rel="noopener">${esc(au.titulo)}</a>` : esc(au.titulo)}</span>` : '';
  return `<div class="blk"><span class="t" title="Ordem do bloco no dia">${j + 1}º</span><span><span class="dot" style="background:${cor(b.t.i)}"></span>${esc(b.t.t.nome)}<br><span class="k">${b.tipo} · ${b.dur} min</span>${mat}</span><input type="checkbox" data-done="${esc(id)}" data-top="${esc(b.t.id)}" data-day="${d.key}" ${S.done[id] ? 'checked' : ''} aria-label="Concluído"></div>`;
}

function diaHTML(S, d) {
  const marca = d.esp ? ' <span class="small mute" style="font-weight:400">horário especial</span>' : '';
  const aviso = d.prova ? '<p class="no">Dia da prova</p>'
    : d.vespera ? '<p class="small mute">Véspera: só revisão leve dos tópicos de maior peso, sem conteúdo novo. Descanse à noite.</p>' : '';
  const corpo = d.blocos.length ? d.blocos.map((b, j) => blocoHTML(S, d, b, j)).join('') : (d.prova ? '' : '<p class="small mute">Sem horas disponíveis.</p>');
  return `<div class="day${d.vespera ? ' vespera' : ''}"><h3>${DIAS[d.dia.getDay()]} ${dm(d)}${marca}</h3>${aviso}${corpo}</div>`;
}

export function montar(ctx) {
  $('semAnt').addEventListener('click', () => { semIdx--; render(ctx); });
  $('semProx').addEventListener('click', () => { semIdx++; render(ctx); });
  $('foco').addEventListener('change', () => { ctx.S.foco = $('foco').value; ctx.salvar(); render(ctx); });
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
    const S = ctx.S, P = gerarPlano(S, ctx.topicos(), hoje()), vis = semana(P, semIdx);
    const f = d => d.dia.toLocaleDateString('pt-BR');
    $('printTit').innerHTML = `<h2>Sistema DizTudo – plano de estudos</h2><p>${esc(S.cargo || '')} · ${esc(BANCAS[S.banca].nome)}${S.prova ? ' · prova em ' + isoParaBR(S.prova) : ''}</p><p>Semana de ${f(vis[0])} a ${f(vis[vis.length - 1])} · gerado em ${new Date().toLocaleDateString('pt-BR')} · ${esc(FORMULAS[S.foco || 'fraco'].split(':')[0])}</p>`;
    if (ctx.modo === 'prototipo') { $('impMsg').textContent = 'Aqui no Claude a impressão é bloqueada. Abra o DizTudo no portal (pessoal.kovags.com/diztudo) e use este botão lá.'; return; }
    try { window.print(); } catch (e) { $('impMsg').textContent = 'O navegador não permitiu abrir a impressão. Use Ctrl+P (ou Compartilhar > Imprimir no celular).'; }
  });
}

export function render(ctx) {
  const S = ctx.S;
  const P = gerarPlano(S, ctx.topicos(), hoje());
  semIdx = Math.max(0, Math.min(semIdx, P.semanas - 1));
  const vis = semana(P, semIdx);
  const mediaDom = P.tops.reduce((a, t) => a + t.p, 0) / Math.max(1, P.tops.length);
  $('kpis').innerHTML = `<div><b>${P.falta != null ? P.falta : '–'}</b>dias até a prova</div><div><b>${P.semanas}</b>semanas planejadas</div><div><b>${num(minutos(vis) / 60)}h</b>nesta semana</div><div><b>${P.tops.length}</b>tópicos no edital</div><div><b>${pct(mediaDom)}</b>domínio médio estimado</div>`;
  $('foco').value = S.foco || 'fraco';
  $('formula').textContent = FORMULAS[S.foco || 'fraco'];
  const I = ctx.incid();
  $('incSrc').textContent = I ? `Incidência calculada a partir de ${I.tot} itens classificados de ${I.np} provas reais.` : 'Incidência estimada pelos asteriscos do edital. Importe provas reais na aba Provas para calcular a incidência de verdade.';
  $('fase').textContent = (P.reta ? 'Fase: reta final – mais revisões e questões, menos teoria nova.' : 'Fase: construção de base – teoria seguida de questões, com revisões em 1, 7 e 30 dias.') + ' A véspera da prova é só revisão.'
    + (Object.keys(S.prof).length ? '' : ' Enquanto você não responde questões, o domínio vem da autoavaliação da aba Perfil; ajuste-a para o plano refletir o que você sabe menos.');
  $('semLabel').textContent = vis.length ? `Semana ${semIdx + 1} de ${P.semanas} · ${dm(vis[0])} a ${dm(vis[vis.length - 1])}` : '';
  $('semAnt').disabled = semIdx <= 0;
  $('semProx').disabled = semIdx >= P.semanas - 1;
  $('semNota').textContent = S.prova ? '' : 'Informe a data da prova na aba Edital para o plano ir até ela. Sem data, mostro 4 semanas.';
  $('semana').innerHTML = vis.map(d => diaHTML(S, d)).join('');
  $('prioBody').innerHTML = [...P.tops].sort((a, b) => b.prio - a.prio).map(t => `<tr><td>${esc(t.t.nome)}${t.inc > 1.2 ? ' <span class="small mute">alta incidência</span>' : ''}</td><td><span class="dot" style="background:${cor(t.i)}"></span>${esc(t.d.nome)}</td><td class="n">${pct(t.p)}</td><td class="n">${t.prio.toFixed(2)}</td></tr>`).join('');
}
