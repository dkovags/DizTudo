// Aba 4: questões (provas reais, banco de exemplo ou inéditas por IA).
import { $, esc } from './util.js';
import { BANCAS, ERROS } from '../dominio/bancas.js';
import { tid } from '../dominio/edital.js';
import { registrarResposta, classificarErro } from '../dominio/proficiencia.js';
import { itensReais } from '../dominio/provas.js';
import { BANCO } from '../dados/catalogo.js';
import { questoesDoCaderno } from '../dominio/caderno.js';

import { montarCombo } from './combo.js?v=10';
import { montarCatalogo, recorte, opcoesNivel, planejarQuestoes } from '../dominio/navegacao-ia.js?v=12';

const combos=new Map();
let catalogoRemoto=null, carregandoCatalogo=null, catalogoIA=[];
function sincronizarCombos(){for(const c of combos.values())c.sync();}
let pedido=0;
let QS = [];
let limiteVisivel = Infinity;
let modoQuestao = null;
let pedidoIA=0;
const sessoes=new Map();
function trocarModo(ctx,modo){
  if(modoQuestao!==modo){
    if(modoQuestao){sessoes.set(modoQuestao,{QS,limiteVisivel,contexto:$('qContexto').textContent});}
    ++pedido;++pedidoIA;$('cadMontar').disabled=false;$('gerar').disabled=false;$('cadMsg').textContent='';$('qMsg').textContent='';
    const s=sessoes.get(modo);QS=s?.QS||[];limiteVisivel=s?.limiteVisivel??Infinity;$('qContexto').textContent=s?.contexto||'';
    modoQuestao=modo;
  }
  $('qModoReal').setAttribute('aria-pressed',String(modo==='real'));$('qModoIA').setAttribute('aria-pressed',String(modo==='ia'));
  $('cadBox').hidden=modo!=='real'||!ctx.api;$('qIAPanel').hidden=modo!=='ia';
  $('qContexto').hidden=!$('qContexto').textContent;
  if(modo==='ia')carregarCatalogo(ctx);
  rLista(ctx);
}
export function indicesPorFormato(lista, formato, limite=Infinity) {
  return lista.map((q,i)=>({q,i})).filter(({q})=>!formato||q.tipo===formato).slice(0,limite);
}
let assuntosDoCargo = {};
let hierarquia = {};
function opcoes(itens) {
  return Object.entries(itens).map(([codigo, nome]) => `<option value="${esc(codigo)}">${esc(nome)}</option>`).join('');
}
function listarFolhas() {
  const pai = $('cadPai').value;
  const itens = Object.fromEntries(Object.entries(assuntosDoCargo).filter(([k]) =>
    $('cadPaiBox').hidden || (Number(hierarquia[k]?.nivel)!==1 && (!pai || hierarquia[k]?.pai === pai))));
  $('cadAss').innerHTML = '<option value="">Todos</option>' + opcoes(itens);
  sincronizarCombos();
}

function preencherNivel(id, pares, valor=''){
  const s=$(id);s.innerHTML='<option value="">Todos</option>'+pares.map(([v,n])=>'<option value="'+esc(v)+'">'+esc(n)+'</option>').join('');
  s.value=Array.from(s.options).some(o=>o.value===valor)?valor:'';
  combos.get(id)?.sync();
}
function rTopicos(ctx, sel){
  const antigo={disc:$('qDisc').value,pai:$('qPai').value,top:$('qTop').value};
  catalogoIA=montarCatalogo(catalogoRemoto,ctx.topicos());
  const alvo=sel?catalogoIA.find(r=>r.top?.id===sel):null;
  preencherNivel('qDisc',opcoesNivel(catalogoIA,'disc'),alvo?.disc??antigo.disc);
  preencherNivel('qPai',opcoesNivel(recorte(catalogoIA,$('qDisc').value),'pai',$('qDisc').value),alvo?.pai??antigo.pai);
  preencherNivel('qTop',opcoesNivel(recorte(catalogoIA,$('qDisc').value,$('qPai').value),'top',$('qDisc').value),alvo?.id??antigo.top);
}
function atualizarFiltrosIA(nivel){
  if(nivel==='disc')preencherNivel('qPai',opcoesNivel(recorte(catalogoIA,$('qDisc').value),'pai',$('qDisc').value));
  preencherNivel('qTop',opcoesNivel(recorte(catalogoIA,$('qDisc').value,$('qPai').value),'top',$('qDisc').value));
}
function carregarCatalogo(ctx){
  if(!ctx.api||catalogoRemoto||carregandoCatalogo)return;
  carregandoCatalogo=ctx.api.chamar('GET','/acervo/taxonomia').then(r=>{
    if(!r||!Array.isArray(r.conteudos))throw new Error('Catálogo inválido');
    const t=catalogoIA.find(x=>x.id===$('qTop').value)?.top?.id;
    catalogoRemoto=r;rTopicos(ctx,t);
  }).catch(()=>{if(modoQuestao==='ia')$('qMsg').textContent='Taxonomia indisponível. Usando conteúdos do edital.';}).finally(()=>{carregandoCatalogo=null;});
}

function usarBanco(ctx) {
  limiteVisivel=+$('qN').value;
  const formato=$('qFormato').value;
  const t = catalogoIA.find(r=>r.id===$('qTop').value)?.top;
  if (t) {
    const re = itensReais(ctx.P, t.id);
    if (re.some(q=>!formato||q.tipo===formato)) { QS = re; $('qMsg').textContent = `${re.length} itens reais disponíveis neste tópico.`; rLista(ctx); return; }
  }
  if(formato==='ME'){QS=[];$('qMsg').textContent='Banco de exemplo: apenas C/E.';rLista(ctx);return;}
  const nome = t ? t.t.nome.toLowerCase() : '';
  let qs = BANCO.filter(q => q.top === nome);
  $('qMsg').textContent = qs.length ? 'Banco de exemplo do tópico.' : 'Banco de exemplo geral.';
  if (!qs.length) qs = BANCO;
  const tops = ctx.topicos();
  QS = qs.map(q => { const tt = tops.find(x => x.t.nome.toLowerCase() === q.top); return { ...q, alternativas: [], tipo: 'CE', top: tt ? tt.id : null, origem: 'Banco de exemplo' }; });
  rLista(ctx);
}

async function montarCaderno(ctx) {
  const token=++pedido;
  const formato=$('qFormato').value, quantidade=+$('cadN').value;
  const q = new URLSearchParams({ banca: $('cadBanca').value, disciplina: $('cadDisc').value, assunto: $('cadAss').value || $('cadPai').value,
    anos: $('cadAnos').value, n: formato?'60':String(quantidade), criterio: $('cadCrit').value });
  $('cadMontar').disabled = true; $('cadMsg').textContent = 'Montando…';
  try {
    const r = await ctx.api.chamar('GET', '/acervo/caderno?' + q.toString());
    if(token!==pedido)return;
    const atual = $('cadAss').value;
    const disciplina = $('cadDisc').value, pai = $('cadPai').value;
    if (r.disciplinas) $('cadDisc').innerHTML = opcoes(r.disciplinas);
    $('cadDisc').value = disciplina;
    hierarquia = r.hierarquia || {};
    assuntosDoCargo = r.assuntos || {};
    const pais = Object.fromEntries(Object.entries(assuntosDoCargo).filter(([k]) => Number(hierarquia[k]?.nivel) === 1));
    $('cadPaiBox').hidden = !Object.keys(pais).length;
    $('cadPai').innerHTML = '<option value="">Todos</option>' + opcoes(pais);
    $('cadPai').value = pai in pais ? pai : '';
    listarFolhas();
    if(Array.from($('cadAss').options).some(o=>o.value===atual)) $('cadAss').value = atual;
    sincronizarCombos();
    // O conteúdo escolhido para IA não é um filtro nem um vínculo válido para o acervo.
    QS = questoesDoCaderno(r.questoes, ctx.topicos(), null);
    $('qContexto').textContent='';$('qContexto').hidden=true;
    limiteVisivel=quantidade;
    $('cadMsg').textContent = QS.length ? '' : 'Nenhuma questão neste recorte. Altere os filtros.';
    $('qMsg').textContent = '';
    rLista(ctx);
  } catch (e) {
    if(token===pedido)$('cadMsg').textContent = e.message || 'Não consegui montar o caderno.';
  }
  if(token===pedido)$('cadMontar').disabled = false;
}

async function gerar(ctx) {
  if(!ctx.ia.disponivel)return;
  if(carregandoCatalogo)await carregandoCatalogo;
  if(modoQuestao!=='ia')return;
  const escolhidos=recorte(catalogoIA,$('qDisc').value,$('qPai').value,$('qTop').value);
  const n=+$('qN').value;
  const roteiro=planejarQuestoes(escolhidos,n);
  if(!roteiro.length){$('qMsg').textContent='Nenhum conteúdo disponível neste recorte.';return;}
  const contextoIA=['Inéditas (IA)',$('qDisc').selectedOptions[0]?.text,$('qPai').selectedOptions[0]?.text,$('qTop').selectedOptions[0]?.text].filter(x=>x&&x!=='Todos').join(' · ');
  const token=++pedidoIA;
  $('gerar').disabled = true; $('qMsg').textContent = 'Gerando questões…';
  try {
    const banca=BANCAS[ctx.S.banca], formato=$('qFormato').value;
    const perfil=formato?{...banca,tipo:formato,estilo:banca.estilo+'; para esta geração, o formato obrigatório prevalece: '+(formato==='CE'?'Certo/Errado':'múltipla escolha')}:banca;
    const novas = await ctx.ia.gerarQuestoes({ banca: perfil, cargo: ctx.S.cargo, roteiro, n });
    if(token!==pedidoIA)return;
    QS=novas;$('qContexto').textContent=contextoIA;$('qContexto').hidden=!QS.length;
    limiteVisivel=+$('qN').value;
    $('qMsg').textContent = QS.length ? '' : 'Não veio nenhuma questão válida. Tente de novo.';
    rLista(ctx);
  } catch (e) {
    if(token!==pedidoIA)return;
    $('qMsg').textContent = e && e.code === 'rate_limited' ? 'Muitas solicitações; aguarde um pouco.' : e && e.code === 'not_granted' ? 'Geração por IA não autorizada nesta visualização.' : 'Falha ao gerar. Tente de novo.';
  }
  $('gerar').disabled = false;
}

function rLista(ctx) {
  const resp = q => q.resp && q.resp !== 'branco';
  const visiveis=indicesPorFormato(QS,$('qFormato').value,limiteVisivel);
  const lista=visiveis.map(({q})=>q);
  const msg=$('qFormatoMsg');
  msg.hidden=!QS.length;
  msg.textContent=lista.length?lista.length+' questões · '+QS.length+' carregadas':'Sem questões deste formato no caderno.';
  const C = lista.filter(q => resp(q) && q.resp === q.gabarito).length;
  const E = lista.filter(q => resp(q) && q.resp !== q.gabarito).length;
  const cebr = lista.length && lista.every(q=>q.tipo==='CE');
  $('placar').innerHTML = lista.length ? `<div><b>${C}</b>acertos</div><div><b>${E}</b>erros</div>${cebr ? `<div><b>${C - E}</b>nota líquida (C − E)</div>` : ''}` : '';
  $('lista').innerHTML = visiveis.map(({q,i},ordem) => {
    const L = 'ABCDE', feita = !!q.resp;
    const opts = q.tipo === 'CE'
      ? `<div class="opts">${['C', 'E'].map(o => `<button type="button" class="btn ${q.resp === o ? '' : 'alt'}" data-q="${i}" data-r="${o}" ${feita ? 'disabled' : ''}>${o === 'C' ? 'Certo' : 'Errado'}</button>`).join('')}<button type="button" class="btn alt" data-q="${i}" data-r="branco" ${feita ? 'disabled' : ''}>Deixar em branco</button></div>`
      : `<div class="opt-list">${q.alternativas.map((a, j) => `<button type="button" class="btn ${q.resp === L[j] ? '' : 'alt'}" data-q="${i}" data-r="${L[j]}" ${feita ? 'disabled' : ''}><b class="dt-alt-letra">${L[j]})</b><span class="dt-alt-texto">${esc(a)}</span></button>`).join('')}</div>`;
    let res = '';
    if (feita) {
      const certo = q.resp === q.gabarito, branco = q.resp === 'branco';
      const expl = q.expl ? `<p class="small" style="white-space:pre-wrap">${esc(q.expl)}</p>` : (q.real && ctx.ia.disponivel ? `<button class="btn alt" type="button" data-x="${i}" style="margin-bottom:8px">Explicar o gabarito com IA</button>` : '');
      res = `<div class="res"><p>${branco ? '<span class="mute">Em branco.</span>' : certo ? '<span class="ok">Acertou.</span>' : '<span class="no">Errou.</span>'} Gabarito: <b>${esc(q.tipo === 'CE' ? (q.gabarito === 'C' ? 'Certo' : 'Errado') : q.gabarito)}</b></p>${q.fundamentacao ? `<p class="small"><b>Fundamentação:</b> ${esc(q.fundamentacao)}</p>` : ''}${expl}${q.comentario ? `<p class="small">${esc(q.comentario)}</p>` : ''}${q.pegadinha ? `<p class="small"><b>Ponto explorado:</b> ${esc(q.pegadinha)}</p>` : ''}
      ${!certo ? `<p class="small" style="margin:8px 0 0"><b>Por que errou?</b></p><div class="chips">${Object.entries(ERROS).map(([k, v]) => `<button type="button" data-q="${i}" data-e="${k}" aria-pressed="${q.erro === k}">${v}</button>`).join('')}</div>` : ''}</div>`;
    }
    return `<div class="q"><p class="small mute">${ordem + 1} · ${esc(q.origem)}</p>${q.base ? `<div class="base">${esc(q.base)}</div>` : ''}<p class="en">${esc(q.enunciado)}</p>${opts}${res}</div>`;
  }).join('');
}

export function montar(ctx) {
  $('banco').hidden=ctx.modo!=='prototipo';
  $('qModoReal').hidden=!ctx.api;
  $('qModoReal').addEventListener('click',()=>trocarModo(ctx,'real'));
  $('qModoIA').addEventListener('click',()=>trocarModo(ctx,'ia'));
  $('banco').addEventListener('click', () => usarBanco(ctx));
  $('qFormato').addEventListener('change',()=>rLista(ctx));
  for(const id of ['cadDisc','cadPai','cadAss','qDisc','qPai','qTop']) combos.set(id,montarCombo($(id)));
  $('qDisc').addEventListener('change',()=>atualizarFiltrosIA('disc'));
  $('qPai').addEventListener('change',()=>atualizarFiltrosIA('pai'));
  if (ctx.api) {
    $('cadBox').hidden = false;
    if (['cebraspe', 'fgv'].includes(ctx.S.banca)) $('cadBanca').value = ctx.S.banca;
    $('cadPai').addEventListener('change', listarFolhas);
    $('cadDisc').addEventListener('change', () => {
      hierarquia={};assuntosDoCargo={};
      $('cadPai').innerHTML='<option value="">Todos</option>';
      $('cadAss').innerHTML='<option value="">Todos</option>';
      sincronizarCombos();montarCaderno(ctx);
    });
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
      if(t){registrarResposta(ctx.S, q.top, t.p, q.resp, q.gabarito);ctx.salvar();}
      rLista(ctx); ctx.desenhar();
    }
    if (b.dataset.e) {
      classificarErro(ctx.S, q.top, q.erro, b.dataset.e);
      q.erro = b.dataset.e;
      ctx.salvar(); rLista(ctx);
    }
  });
  // Abre um tópico sem chamar IA automaticamente e sem misturar questões de outros tópicos.
  ctx.praticarTopico = id => {
    if (!ctx.achar(id)) return;
    ctx.abrir('questoes');
    rTopicos(ctx,id);
    const re=itensReais(ctx.P,id);
    trocarModo(ctx,re.length?'real':'ia');
    QS=re;limiteVisivel=+$('qN').value;
    $('qContexto').textContent=re.length?'Questões importadas · '+ctx.achar(id).t.nome:'';$('qContexto').hidden=!re.length;
    $('cadMsg').textContent='';
    $('qMsg').textContent=QS.length?re.length+' itens reais disponíveis neste tópico.':'Tópico selecionado.';
    rLista(ctx);
    // Não abrir automaticamente o teclado nem limpar a seleção ao entrar pelo painel.
  };
  // Usado pela aba Lacunas: abre as questões já no tópico fraco.
  ctx.reforcar = id => {
    ctx.abrir('questoes');
    trocarModo(ctx,'ia');rTopicos(ctx, id);
    if (ctx.ia.disponivel) gerar(ctx); else if(ctx.modo==='prototipo')usarBanco(ctx);
  };
}

export function aoMudarIA(ctx) {
  $('gerar').hidden = $('qNote').hidden = !ctx.ia.disponivel;
}

export function render(ctx) {
  rTopicos(ctx);
  if(!modoQuestao)trocarModo(ctx,ctx.api?'real':'ia');
  rLista(ctx);
}
