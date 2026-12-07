// Aba 4: questões (provas reais, banco de exemplo ou inéditas por IA).
import { $, esc } from './util.js';
import { BANCAS, ERROS } from '../dominio/bancas.js';
import { tid } from '../dominio/edital.js';
import { registrarResposta, classificarErro } from '../dominio/proficiencia.js';
import { itensReais } from '../dominio/provas.js';
import { BANCO } from '../dados/catalogo.js';
import { questoesDoCaderno } from '../dominio/caderno.js';

import { chaveConceito, filtroConceito } from '../dominio/referencias.mjs';

let QS = [];
let catalogoCaderno = null;

// Referências são exibidas como caminhos de navegação, não novas classificações.
function assuntosDoCatalogo() {
  const disciplina = $('cadDisc').value;
  const atual = $('cadAss').value;
  const itens = catalogoCaderno.assuntos.filter(x => x.disciplina_exibicao === disciplina);
  const nativos = itens.some(x => x.disciplina_canonica === disciplina);
  $('cadAss').innerHTML = (nativos ? '<option value="">Todos da disciplina (sem referências)</option>' : '') +
    itens.map(x => {
      const origem = x.disciplina_canonica === disciplina ? '' :
        ' · referência de ' + catalogoCaderno.disciplinas[x.disciplina_canonica] +
        (x.contexto === 'edital_composto' ? ' (edital composto)' : '');
      const nome = x.grupo === x.nome ? x.nome : x.grupo + ' / ' + x.nome;
      return `<option value="${esc(chaveConceito(x))}">${esc(nome + origem)}</option>`;
    }).join('');
  if (Array.from($('cadAss').options).some(o => o.value === atual)) $('cadAss').value = atual;
}

async function carregarCatalogo(ctx) {
  try {
    const catalogo = await ctx.api.chamar('GET', '/acervo/taxonomia');
    if (!catalogo || !catalogo.disciplinas || !Array.isArray(catalogo.assuntos) || !catalogo.assuntos.length) return;
    const disponiveis = new Set(catalogo.assuntos.map(x => x.disciplina_exibicao));
    const atual = $('cadDisc').value;
    catalogoCaderno = catalogo;
    $('cadDisc').innerHTML = Object.entries(catalogo.disciplinas).filter(([k]) => disponiveis.has(k))
      .map(([k,v]) => `<option value="${esc(k)}">${esc(v)}</option>`).join('');
    if (disponiveis.has(atual)) $('cadDisc').value = atual;
    assuntosDoCatalogo();
  } catch (e) { /* Compatibilidade com API anterior à migração. */ }
}


function rTopicos(ctx, sel) {
  const S = ctx.S;
  const cur = sel || $('qTop').value;
  $('qTop').innerHTML = S.disc.map(d => `<optgroup label="${esc(d.nome)}">${d.top.map(t => `<option value="${esc(tid(d, t))}">${esc(t.nome)}</option>`).join('')}</optgroup>`).join('');
  const tops = ctx.topicos();
  if (cur && tops.some(t => t.id === cur)) $('qTop').value = cur;
  else if (tops.length) $('qTop').value = [...tops].sort((a, b) => b.prio - a.prio)[0].id;
}

function usarBanco(ctx) {
  const t = ctx.achar($('qTop').value);
  if (t) {
    const re = itensReais(ctx.P, t.id);
    if (re.length) { QS = re.slice(0, +$('qN').value); $('qMsg').textContent = `${re.length} itens reais disponíveis neste tópico.`; rLista(ctx); return; }
  }
  const nome = t ? t.t.nome.toLowerCase() : '';
  let qs = BANCO.filter(q => q.top === nome);
  $('qMsg').textContent = qs.length ? 'Sem itens de provas reais neste tópico; usando o banco de exemplo.' : 'Sem itens reais nem de exemplo para este tópico; mostrando o banco de exemplo inteiro.';
  if (!qs.length) qs = BANCO;
  const tops = ctx.topicos();
  QS = qs.map(q => { const tt = tops.find(x => x.t.nome.toLowerCase() === q.top); return { ...q, alternativas: [], tipo: 'CE', top: tt ? tt.id : $('qTop').value, origem: 'Banco de exemplo' }; });
  rLista(ctx);
}

async function montarCaderno(ctx) {
  let filtro;
  try { filtro = filtroConceito(catalogoCaderno, $('cadDisc').value, $('cadAss').value); }
  catch (e) { $('cadMsg').textContent = e.message; return; }
  const q = new URLSearchParams({ banca: $('cadBanca').value, ...filtro,
    anos: $('cadAnos').value, n: $('cadN').value, criterio: $('cadCrit').value });
  $('cadMontar').disabled = true; $('cadMsg').textContent = 'Montando…';
  try {
    const r = await ctx.api.chamar('GET', '/acervo/caderno?' + q.toString());
    if (!catalogoCaderno) {
      const atual = $('cadAss').value;
      $('cadAss').innerHTML = '<option value="">Todos</option>' + Object.entries(r.assuntos || {}).map(([k, v]) => `<option value="${esc(k)}">${esc(v)}</option>`).join('');
      $('cadAss').value = atual;
    }
    QS = questoesDoCaderno(r.questoes, ctx.topicos(), $('qTop').value);
    $('cadMsg').textContent = QS.length ? `${QS.length} questões reais.` : 'Ainda não há questões classificadas com gabarito nesse recorte. A classificação roda aos poucos; tente um período maior ou volte mais tarde.';
    $('qMsg').textContent = '';
    rLista(ctx);
  } catch (e) {
    $('cadMsg').textContent = e.message || 'Não consegui montar o caderno.';
  }
  $('cadMontar').disabled = false;
}

async function gerar(ctx) {
  const t = ctx.achar($('qTop').value);
  if (!t || !ctx.ia.disponivel) return;
  $('gerar').disabled = true; $('qMsg').textContent = 'Gerando questões…';
  try {
    QS = await ctx.ia.gerarQuestoes({ banca: BANCAS[ctx.S.banca], cargo: ctx.S.cargo, topico: t, n: +$('qN').value });
    $('qMsg').textContent = QS.length ? '' : 'Não veio nenhuma questão válida. Tente de novo.';
    rLista(ctx);
  } catch (e) {
    $('qMsg').textContent = e && e.code === 'rate_limited' ? 'Muitas solicitações; aguarde um pouco.' : e && e.code === 'not_granted' ? 'Geração por IA não autorizada nesta visualização.' : 'Falha ao gerar. Tente de novo.';
  }
  $('gerar').disabled = false;
}

function rLista(ctx) {
  const resp = q => q.resp && q.resp !== 'branco';
  const C = QS.filter(q => resp(q) && q.resp === q.gabarito).length;
  const E = QS.filter(q => resp(q) && q.resp !== q.gabarito).length;
  const cebr = QS.length && QS[0].tipo === 'CE';
  $('placar').innerHTML = QS.length ? `<div><b>${C}</b>acertos</div><div><b>${E}</b>erros</div>${cebr ? `<div><b>${C - E}</b>nota líquida (C − E)</div>` : ''}` : '';
  $('lista').innerHTML = QS.map((q, i) => {
    const L = 'ABCDE', feita = !!q.resp;
    const opts = q.tipo === 'CE'
      ? `<div class="opts">${['C', 'E'].map(o => `<button type="button" class="btn ${q.resp === o ? '' : 'alt'}" data-q="${i}" data-r="${o}" ${feita ? 'disabled' : ''}>${o === 'C' ? 'Certo' : 'Errado'}</button>`).join('')}<button type="button" class="btn alt" data-q="${i}" data-r="branco" ${feita ? 'disabled' : ''}>Deixar em branco</button></div>`
      : `<div class="opt-list">${q.alternativas.map((a, j) => `<button type="button" class="btn ${q.resp === L[j] ? '' : 'alt'}" data-q="${i}" data-r="${L[j]}" ${feita ? 'disabled' : ''}><b>${L[j]})</b> ${esc(a)}</button>`).join('')}</div>`;
    let res = '';
    if (feita) {
      const certo = q.resp === q.gabarito, branco = q.resp === 'branco';
      const expl = q.expl ? `<p class="small" style="white-space:pre-wrap">${esc(q.expl)}</p>` : (q.real && ctx.ia.disponivel ? `<button class="btn alt" type="button" data-x="${i}" style="margin-bottom:8px">Explicar o gabarito com IA</button>` : '');
      res = `<div class="res"><p>${branco ? '<span class="mute">Em branco.</span>' : certo ? '<span class="ok">Acertou.</span>' : '<span class="no">Errou.</span>'} Gabarito: <b>${esc(q.tipo === 'CE' ? (q.gabarito === 'C' ? 'Certo' : 'Errado') : q.gabarito)}</b></p>${q.fundamentacao ? `<p class="small"><b>Fundamentação:</b> ${esc(q.fundamentacao)}</p>` : ''}${expl}${q.comentario ? `<p class="small">${esc(q.comentario)}</p>` : ''}${q.pegadinha ? `<p class="small"><b>Ponto explorado:</b> ${esc(q.pegadinha)}</p>` : ''}
      ${!certo ? `<p class="small" style="margin:8px 0 0"><b>Por que errou?</b></p><div class="chips">${Object.entries(ERROS).map(([k, v]) => `<button type="button" data-q="${i}" data-e="${k}" aria-pressed="${q.erro === k}">${v}</button>`).join('')}</div>` : ''}</div>`;
    }
    return `<div class="q"><p class="small mute">${i + 1} · ${esc(q.origem)}</p>${q.base ? `<div class="base">${esc(q.base)}</div>` : ''}<p class="en">${esc(q.enunciado)}</p>${opts}${res}</div>`;
  }).join('');
}

export function montar(ctx) {
  $('banco').addEventListener('click', () => usarBanco(ctx));
  if (ctx.api) {
    $('cadBox').hidden = false;
    if (['cebraspe', 'fgv'].includes(ctx.S.banca)) $('cadBanca').value = ctx.S.banca;
    $('cadDisc').addEventListener('change', () => {
      if (catalogoCaderno) assuntosDoCatalogo();
      else $('cadAss').innerHTML = '<option value="">Todos</option>';
    });
    carregarCatalogo(ctx);
    $('cadMontar').addEventListener('click', () => montarCaderno(ctx));
  }
  $('gerar').addEventListener('click', () => gerar(ctx));
  $('lista').addEventListener('click', async e => {
    const b = e.target.closest('button');
    if (!b) return;
    if (b.dataset.x != null) {
      const q = QS[b.dataset.x];
      if (!q || !ctx.ia.disponivel) return;
      b.disabled = true; b.textContent = 'Explicando…';
      try { q.expl = await ctx.ia.explicarItem(q); } catch (err) { q.expl = 'Não foi possível gerar a explicação agora.'; }
      rLista(ctx); return;
    }
    const q = QS[b.dataset.q];
    if (!q) return;
    if (b.dataset.r && !q.resp) {
      q.resp = b.dataset.r;
      const t = ctx.achar(q.top);
      registrarResposta(ctx.S, q.top, t ? t.p : 0.3, q.resp, q.gabarito);
      ctx.salvar(); rLista(ctx); ctx.desenhar();
    }
    if (b.dataset.e) {
      classificarErro(ctx.S, q.top, q.erro, b.dataset.e);
      q.erro = b.dataset.e;
      ctx.salvar(); rLista(ctx);
    }
  });
  // Usado pela aba Lacunas: abre as questões já no tópico fraco.
  ctx.reforcar = id => {
    ctx.abrir('questoes');
    rTopicos(ctx, id);
    if (ctx.ia.disponivel) gerar(ctx); else usarBanco(ctx);
  };
}

export function aoMudarIA(ctx) {
  $('gerar').hidden = !ctx.ia.disponivel;
}

export function render(ctx) {
  rTopicos(ctx);
  rLista(ctx);
}
