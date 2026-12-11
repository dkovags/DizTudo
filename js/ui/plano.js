// Aba 3: plano até a prova, por semana, com semana fixa, atrasados e impressão.
import { $, esc, pct, num, cor, DIAS, linkSeguro } from './util.js';
import { gerarPlano, congelar, semana, minutos, listarAtrasados, redistribuirAtrasados, descartarAtrasados, ATRASO_MAX_FRACAO, TIPOS } from '../dominio/plano.js?v=26';
import { FORMULAS } from '../dominio/prioridade.js';
import { BANCAS } from '../dominio/bancas.js';
import { hoje, isoParaBR, deISO, ds } from '../dominio/datas.js';
import { copiarAgenda, moverAtividade, ordenarAtividade, trocarAtividades } from '../dominio/ajuste-plano.js?v=24';
import { horasDoDia } from '../dominio/plano.js?v=26';
import { proxAula } from '../dominio/material.js';
import { excluidosPlano, retirarConteudo, reincluirConteudo, retirarAtividade } from '../dominio/exclusoes-plano.js?v=26';
import { nrm } from '../dominio/edital.js';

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
  const editavel=!d.previsao&&!d.prova&&!d.vespera&&b.tipo!==TIPOS.vespera&&!!S.agenda[d.key];
  const grip=editavel?`<button class="plan-grip nao-imprimir" type="button" data-plan-grip aria-label="Mover ${esc(b.t.t.nome)}" title="Arraste ou toque para mover" ${S.done[b.id]?'hidden':''}><svg viewBox="0 0 16 20" width="16" height="20" aria-hidden="true"><path d="M5 4h.01M11 4h.01M5 10h.01M11 10h.01M5 16h.01M11 16h.01" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round"/></svg></button>`:'';
  return `<div class="blk" data-plan-id="${esc(b.id)}"><span class="plan-order"><span class="t" title="Ordem do bloco no dia">${j + 1}º</span>${grip}</span><span><span class="dot" style="background:${cor(b.t.i)}"></span>${esc(b.t.t.nome)}<br><span class="plan-disc">${esc(b.t.d.nome)}</span><br><span class="k">${atr}${b.tipo} · ${b.dur} min</span>${mat}</span><input type="checkbox" data-done="${esc(b.id)}" data-top="${esc(b.t.id)}" data-day="${d.key}" ${S.done[b.id] ? 'checked' : ''} aria-label="Concluído"></div>`;
}

function diaHTML(S, d) {
  const marcas = (d.hoje ? '<span class="hoje">Hoje</span>' : '')
    + (d.esp ? ' <span class="small mute" style="font-weight:400">horário especial</span>' : '')
    + (d.previsao ? ' <span class="small mute" style="font-weight:400">previsão</span>' : '');
  const aviso = d.prova ? '<p class="no">Dia da prova</p>'
    : d.vespera ? '<p class="small mute">Véspera · revisão leve</p>' : '';
  const corpo = d.blocos.length ? d.blocos.map((b, j) => blocoHTML(S, d, b, j)).join('') : (d.prova ? '' : '<p class="small mute">Sem atividades previstas.</p>');
  return `<div data-plan-dia="${esc(d.key)}" ${!d.previsao&&!d.prova&&!d.vespera&&S.agenda[d.key]?'data-plan-destino':''} class="day${d.vespera ? ' vespera' : ''}${d.previsao ? ' previsao' : ''}"><h3>${DIAS[d.dia.getDay()]} ${dm(d.dia)}${marcas}<small class="plan-day-hours">${num(d.blocos.reduce((a,b)=>a+b.dur,0)/60)}h</small></h3>${!d.prova&&!d.previsao&&S.agenda[d.key]?`<button class="plan-edit-day dt-link" type="button" data-ajustar-dia="${esc(d.key)}">Editar atividades</button>`:''}${aviso}${corpo}</div>`;
}

// Relatório em fluxo contínuo, independente dos cards da interface.
export function relatorioSemanal(S,P,vis,indice){
  const data=d=>d.toLocaleDateString('pt-BR');
  const periodo=vis.length?data(vis[0].dia)+' a '+data(vis[vis.length-1].dia):'Sem período disponível';
  const blocos=vis.flatMap(d=>d.blocos);
  const concluidos=blocos.filter(b=>S.done[b.id]).length;
  const total=num(minutos(vis)/60);
  const banca=BANCAS[S.banca]?.nome||'A definir';
  const dias=vis.map(d=>{
    const dia=DIAS[d.dia.getDay()]+' '+data(d.dia);
    const notas=[d.prova?'Dia da prova':'',d.vespera?'Véspera · revisão leve':'',d.previsao?'Previsão':''].filter(Boolean).join(' · ');
    const linhas=d.blocos.map((b,j)=>{
      const au=proxAula(S,b.t.id);
      const atr=b.de?' · Atrasado de '+dm(deISO(b.de)):'';
      return '<tr><td class="pr-ord">'+(j+1)+'</td><td><b>'+esc(b.t.t.nome)+'</b><div class="pr-disc">'+esc(b.t.d.nome)+'</div>'+(au?'<div class="pr-disc">Material: '+esc(au.titulo)+'</div>':'')+'</td><td>'+esc(b.tipo+atr)+'</td><td class="pr-min">'+b.dur+'</td><td class="pr-check"><span class="pr-square">'+(S.done[b.id]?'✓':'')+'</span></td></tr>';
    }).join('');
    return '<tbody><tr class="pr-day"><th colspan="5">'+esc(dia)+' <span>'+esc(notas)+'</span><small>'+num(d.blocos.reduce((a,b)=>a+b.dur,0)/60)+'h</small></th></tr>'+(linhas||'<tr><td colspan="5" class="pr-disc">'+(d.prova?'Dia da prova':'Sem atividades previstas')+'</td></tr>')+'</tbody>';
  }).join('');
  return '<header class="pr-header"><div class="pr-brand">DizTudo <span>• Plano de estudos</span></div><h1>Plano semanal</h1><p class="pr-cargo">'+esc(S.cargo||'Concurso a definir')+'</p><p>'+esc(banca)+(S.prova?' · Prova: '+esc(isoParaBR(S.prova)):'')+'</p><p class="pr-periodo">'+esc(periodo)+' · Semana '+(indice+1)+' de '+P.semanas+'</p></header><div class="pr-resumo"><span><b>'+total+'h</b> planejadas</span><span><b>'+blocos.length+'</b> atividades</span><span><b>'+concluidos+'/'+blocos.length+'</b> concluídas</span></div>'+(vis.length?'<table class="pr-table"><colgroup><col style="width:7%"><col style="width:43%"><col style="width:31%"><col style="width:10%"><col style="width:9%"></colgroup><thead><tr><th>Nº</th><th>Conteúdo / disciplina</th><th>Atividade</th><th>Min.</th><th>Feito</th></tr></thead>'+dias+'</table>':'<p>Não há atividades planejadas para este período.</p>');
}
function rAtrasos(ctx, tops) {
  const S = ctx.S;
  const pend = listarAtrasados(S, tops, hoje());
  const box = $('atrasos');
  const fila = (S.fila || []).length;
  if (!pend.length && !fila) { box.hidden = true; return pend; }
  box.hidden = false;
  const aberto=box.querySelector('details')?.open||false;
  const itens=[...pend.map(b=>({nome:b.t.t.nome,dur:b.dur,de:b.data})),...(S.fila||[]).map(b=>({nome:tops.find(t=>t.id===b.top)?.t.nome||'Atividade',dur:b.dur,de:b.de}))];
  const total=itens.length;
  box.innerHTML=`<details ${aberto?'open':''}><summary><span><b>${total} ${total===1?'atividade pendente':'atividades pendentes'}</b><small>Reorganizar agenda</small></span><span aria-hidden="true">›</span></summary>
    <ul class="plan-pend-list">${itens.map(b=>'<li>'+esc(b.nome)+' · '+b.dur+' min'+(b.de?' · '+esc(dm(deISO(b.de))):'')+'</li>').join('')}</ul>
    <p class="small mute">As pendências ocupam até ${Math.round(ATRASO_MAX_FRACAO*100)}% do tempo disponível após as revisões.</p>
    <div class="row"><button class="btn" type="button" id="redistribuir">Reorganizar agenda</button>${pend.length?'<button class="btn alt" type="button" id="descartar">Descartar atrasos não redistribuídos</button>':''}</div></details>`;
  return pend;
}

let edicao=null;
function renderEdicao(ctx){
  const a=edicao.agenda[edicao.dia],dias=Object.keys(edicao.agenda);
  const lista=$('planDiaLista');
  lista.innerHTML=a.blocos.map((b,i)=>{
    const t=ctx.achar(b.top),feito=!!ctx.S.done[b.id];
    const op=dias.filter(k=>k!==edicao.dia).map(k=>'<option value="'+esc(k)+'">'+esc(isoParaBR(k))+'</option>').join('');
    const trocas=dias.filter(k=>k!==edicao.dia).map(k=>'<optgroup label="'+esc(isoParaBR(k))+'">'+edicao.agenda[k].blocos.filter(x=>!ctx.S.done[x.id]).map(x=>'<option value="'+esc(x.id)+'" data-dia="'+esc(k)+'">'+esc(ctx.achar(x.top)?.t.nome||x.top)+' · '+x.dur+' min</option>').join('')+'</optgroup>').join('');
    return '<article class="plan-edit-item"><b>'+esc(t?.t.nome||b.top)+'</b><span class="small mute">'+esc(b.tipo)+' · '+b.dur+' min</span>'+(feito?'<span class="small">Concluída</span>':'<div class="plan-edit-controls"><button type="button" class="btn alt" data-ord="-1" data-id="'+esc(b.id)+'" aria-label="Subir atividade" '+(i===0||ctx.S.done[a.blocos[i-1]?.id]?'disabled':'')+'>↑</button><button type="button" class="btn alt" data-ord="1" data-id="'+esc(b.id)+'" aria-label="Descer atividade" '+(i===a.blocos.length-1||ctx.S.done[a.blocos[i+1]?.id]?'disabled':'')+'>↓</button><select aria-label="Dia de destino"><option value="">Mover para…</option>'+op+'</select><button class="btn alt" type="button" data-mover="'+esc(b.id)+'">Mover</button></div><div class="plan-swap"><select aria-label="Atividade para trocar"><option value="">Trocar com…</option>'+trocas+'</select><button class="btn alt" type="button" data-trocar="'+esc(b.id)+'">Trocar</button></div>')+'</article>';
  }).join('')||'<p class="small mute">Nenhuma atividade neste dia.</p>';
}
function abrirEdicao(ctx,dia){
  const agenda=copiarAgenda(ctx.S,hoje());if(!agenda[dia])return;
  edicao={dia,agenda};$('planDiaTitulo').textContent='Atividades de '+isoParaBR(dia);$('planDiaMsg').textContent='';renderEdicao(ctx);$('planDiaDialog').showModal();
}
function montarMovimento(ctx){
  const semanaEl=$('semana'), dlg=$('planMoverDialog'), data=$('planMoverData'), troca=$('planMoverTroca'), erro=$('planMoverErro'), msg=$('planMoverMsg');
  let selecao=null, gesto=null, suprimirClique=0, frame=0, ghost=null, alvo=null, timer=0;
  function aviso(t){clearTimeout(timer);msg.textContent=t;msg.hidden=false;timer=setTimeout(()=>{msg.hidden=true;},5500);}
  function executar(origem,id,destino,outro=''){
    const agenda=copiarAgenda(ctx.S,hoje());
    const e=outro?trocarAtividades(ctx.S,agenda,origem,id,destino,outro):moverAtividade(ctx.S,agenda,origem,id,destino);
    if(e)return e;
    Object.assign(ctx.S.agenda,agenda);ctx.salvar();render(ctx);aviso(outro?'Atividades trocadas.':'Atividade movida para '+isoParaBR(destino)+'.');return '';
  }
  function atualizarTrocas(){
    const k=data.value, agenda=copiarAgenda(ctx.S,hoje());
    troca.replaceChildren(new Option('Sem troca',''));
    for(const b of agenda[k]?.blocos||[]){if(!ctx.S.done[b.id]&&b.tipo!==TIPOS.vespera)troca.add(new Option((ctx.achar(b.top)?.t.nome||b.top)+' · '+b.dur+' min',b.id));}
    troca.disabled=!k||troca.options.length<2;erro.textContent='';
  }
  function abrir(grip){
    const row=grip.closest('[data-plan-id]'), dia=row.closest('[data-plan-dia]').dataset.planDia, id=row.dataset.planId;
    const agenda=copiarAgenda(ctx.S,hoje()), b=agenda[dia]?.blocos.find(x=>x.id===id);
    if(!b||ctx.S.done[id])return;
    selecao={dia,id,top:b.top};$('planDomino').textContent='Já domino este conteúdo';$('planDomino').removeAttribute('data-confirmar');$('planRemoverBloco').textContent='Remover esta atividade';$('planRemoverBloco').removeAttribute('data-confirmar');$('planMoverNome').textContent=(ctx.achar(b.top)?.t.nome||b.top)+' · '+b.dur+' min';
    data.replaceChildren(new Option('Selecione o dia',''));
    for(const k of Object.keys(agenda)){if(k!==dia&&!(ctx.S.prova&&ds(new Date(deISO(k).getFullYear(),deISO(k).getMonth(),deISO(k).getDate()+1))===ctx.S.prova))data.add(new Option(isoParaBR(k),k));}
    atualizarTrocas();dlg.showModal();
  }
  data.addEventListener('change',atualizarTrocas);
  $('planMoverFechar').addEventListener('click',()=>dlg.close());
  dlg.addEventListener('close',()=>{selecao=null;});
  $('planMoverSalvar').addEventListener('click',()=>{if(!selecao)return;const e=executar(selecao.dia,selecao.id,data.value,troca.value);if(e){erro.textContent=e;return;}dlg.close();});
  $('planRemoverBloco').addEventListener('click',()=>{
    if(!selecao)return;
    const b=$('planRemoverBloco');if(!b.dataset.confirmar){b.dataset.confirmar='1';b.textContent='Confirmar remoção';erro.textContent='Somente esta atividade será retirada. O conteúdo continua no plano.';return;}
    if(!retirarAtividade(ctx.S,selecao.dia,selecao.id,hoje())){erro.textContent='Esta atividade não pode ser removida.';return;}
    dlg.close();render(ctx);ctx.salvar();aviso('Atividade removida.');
  });
  $('planDomino').addEventListener('click',()=>{
    if(!selecao)return;
    const b=$('planDomino');if(!b.dataset.confirmar){b.dataset.confirmar='1';b.textContent='Confirmar retirada do conteúdo';erro.textContent='Retira este conteúdo do plano, inclusive revisões. O edital e o desempenho são preservados.';return;}
    retirarConteudo(ctx.S,selecao.top,hoje());dlg.close();render(ctx);ctx.salvar();aviso('Conteúdo retirado. Você pode reincluí-lo em Ajustar plano.');
  });
  semanaEl.addEventListener('click',e=>{const grip=e.target.closest('[data-plan-grip]');if(!grip)return;if(performance.now()<suprimirClique){e.preventDefault();return;}abrir(grip);});
  function limparAlvo(){if(alvo)alvo.classList.remove('plan-drop-target');alvo=null;}
  function detectar(){
    limparAlvo();if(!gesto?.ativo)return;
    const el=document.elementFromPoint(gesto.x,gesto.y),dia=el?.closest('[data-plan-destino]');
    if(!dia||dia.dataset.planDia===gesto.dia)return;
    const row=el.closest('[data-plan-id]');
    alvo=row||dia;alvo.classList.add('plan-drop-target');
  }
  function animar(){
    if(!gesto?.ativo)return;
    const top=72,bottom=innerHeight-70,y=gesto.y;
    const v=y<top+40?-Math.min(18,(top+40-y)/3):y>bottom-40?Math.min(18,(y-bottom+40)/3):0;
    if(v){window.scrollBy(0,v);detectar();}
    frame=requestAnimationFrame(animar);
  }
  function terminar(){
    cancelAnimationFrame(frame);limparAlvo();ghost?.remove();ghost=null;semanaEl.classList.remove('plan-dragging');
    if(gesto?.grip.hasPointerCapture?.(gesto.pointer))gesto.grip.releasePointerCapture(gesto.pointer);
    gesto=null;
  }
  semanaEl.addEventListener('pointerdown',e=>{
    const grip=e.target.closest('[data-plan-grip]');if(!grip||grip.hidden||e.button!==0||gesto)return;
    const row=grip.closest('[data-plan-id]'),dia=row.closest('[data-plan-dia]').dataset.planDia;
    gesto={grip,row,dia,id:row.dataset.planId,pointer:e.pointerId,x0:e.clientX,y0:e.clientY,x:e.clientX,y:e.clientY,ativo:false};
    try{grip.setPointerCapture(e.pointerId);}catch{}
  });
  document.addEventListener('pointermove',e=>{
    if(!gesto||gesto.pointer!==e.pointerId)return;
    gesto.x=e.clientX;gesto.y=e.clientY;
    if(!gesto.ativo&&Math.hypot(gesto.x-gesto.x0,gesto.y-gesto.y0)<8)return;
    if(!gesto.ativo){
      gesto.ativo=true;semanaEl.classList.add('plan-dragging');
      ghost=document.createElement('div');ghost.className='plan-drag-ghost';
      const b=ctx.S.agenda[gesto.dia]?.blocos.find(b=>b.id===gesto.id);
      ghost.textContent=ctx.achar(b?.top)?.t.nome||'Atividade';document.body.append(ghost);
      frame=requestAnimationFrame(animar);
    }
    e.preventDefault();ghost.style.left=gesto.x+'px';ghost.style.top=gesto.y+'px';detectar();
  },{passive:false});
  document.addEventListener('pointerup',e=>{
    if(!gesto||gesto.pointer!==e.pointerId)return;
    if(!gesto.ativo){terminar();return;}
    gesto.x=e.clientX;gesto.y=e.clientY;detectar();
    const dia=alvo?.closest('[data-plan-destino]')?.dataset.planDia, outro=alvo?.dataset.planId||'',{id,dia:origem}=gesto;
    suprimirClique=performance.now()+400;terminar();
    if(!dia)return;
    const err=executar(origem,id,dia,outro);if(err)aviso(err);
  });
  document.addEventListener('pointercancel',e=>{if(gesto?.pointer===e.pointerId)terminar();});
  document.addEventListener('keydown',e=>{if(e.key==='Escape'&&gesto)terminar();});
}
function renderConteudos(ctx){
  const tops=ctx.topicos(), ids=excluidosPlano(ctx.S), select=$('planConteudoDisc'), ant=select.value;
  const nomes=[...new Set(tops.map(t=>t.d.nome))];
  if(JSON.stringify([...select.options].slice(1).map(o=>o.value))!==JSON.stringify(nomes)){
    select.replaceChildren(new Option('Todas',''),...nomes.map(n=>new Option(n,n)));select.value=nomes.includes(ant)?ant:'';
  }
  const busca=nrm($('planConteudoBusca').value).trim(), so=$('planSoRetirados').checked;
  const lista=tops.filter(t=>(!select.value||t.d.nome===select.value)&&(!so||ids.has(t.id))&&nrm(t.d.nome+' '+t.t.nome).includes(busca));
  $('planConteudosTitulo').textContent='Conteúdos do plano'+(ids.size?' ('+tops.filter(t=>ids.has(t.id)).length+' retirados)':'');
  $('planConteudoLista').innerHTML=lista.map(t=>'<div class="plan-conteudo-item"><span><b>'+esc(t.t.nome)+'</b><small>'+esc(t.d.nome)+'</small></span><button type="button" class="btn alt" data-plan-conteudo="'+esc(t.id)+'" data-retirado="'+(ids.has(t.id)?'1':'0')+'">'+(ids.has(t.id)?'Reincluir':'Retirar')+'</button></div>').join('')||'<p class="small mute">Nenhum conteúdo encontrado.</p>';
}
export function montar(ctx) {
  montarMovimento(ctx);
  for(const [id,event] of [['planConteudoDisc','change'],['planConteudoBusca','input'],['planSoRetirados','change']])$(id).addEventListener(event,()=>renderConteudos(ctx));
  $('planConteudoLista').addEventListener('click',e=>{
    const b=e.target.closest('[data-plan-conteudo]');if(!b)return;
    const id=b.dataset.planConteudo;if(!ctx.achar(id))return;
    if(!b.dataset.confirmar){b.dataset.confirmar='1';b.textContent='Confirmar';$('planConteudoMsg').textContent=b.dataset.retirado==='1'?'Reincluir e recalcular as atividades pendentes?':'Retirar do plano, preservando edital e desempenho?';return;}
    if(b.dataset.retirado==='1'){reincluirConteudo(ctx.S,id);ctx.replanejar();}else retirarConteudo(ctx.S,id,hoje());
    render(ctx);ctx.salvar();$('planConteudoMsg').textContent=b.dataset.retirado==='1'?'Conteúdo reincluído.':'Conteúdo retirado.';
  });
  const cfg=$('planConfig'), data=$('planData'), horas=$('planHoras'), dlg=$('planDiaDialog');
  function ajustarData(){horas.value=data.value?horasDoDia(ctx.S,deISO(data.value)).h:'';}
  $('planAjustar').addEventListener('click',()=>{cfg.open=!cfg.open;if(cfg.open){data.min=ds(hoje());data.value=ds(hoje());ajustarData();}});
  cfg.addEventListener('toggle',()=>$('planAjustar').setAttribute('aria-expanded',String(cfg.open)));
  data.addEventListener('change',ajustarData);
  $('planSalvarHoras').addEventListener('click',()=>{
    const k=data.value,h=Number(horas.value);
    if(!k||k<ds(hoje())||ctx.S.prova&&k>=ctx.S.prova||horas.value===''||!horas.checkValidity()||!Number.isFinite(h)){$('recalcMsg').textContent='Informe uma data de estudo e horas válidas.';return;}
    const feitos=(ctx.S.agenda[k]?.blocos||[]).filter(b=>ctx.S.done[b.id]).reduce((a,b)=>a+b.dur,0);
    if(h*60<feitos){$('recalcMsg').textContent='O horário não pode ser menor que o tempo já concluído.';return;}
    ctx.S.horasDia[k]=h;ctx.S.foco=$('foco').value;ctx.replanejar();render(ctx);$('recalcMsg').textContent='Horário e agenda atualizados.';
  });
  $('planDiaFechar').addEventListener('click',()=>dlg.close());dlg.addEventListener('close',()=>{edicao=null;});
  $('planDiaLista').addEventListener('click',e=>{
    const b=e.target.closest('button');if(!b||!edicao)return;
    let msg='';
    if(b.dataset.ord)ordenarAtividade(ctx.S,edicao.agenda,edicao.dia,b.dataset.id,Number(b.dataset.ord));
    if(b.dataset.mover){msg=moverAtividade(ctx.S,edicao.agenda,edicao.dia,b.dataset.mover,b.parentElement.querySelector('select').value);}
    if(b.dataset.trocar){const sel=b.parentElement.querySelector('select'),op=sel.selectedOptions[0];msg=trocarAtividades(ctx.S,edicao.agenda,edicao.dia,b.dataset.trocar,op?.dataset.dia,sel.value);}
    if(!msg)renderEdicao(ctx);$('planDiaMsg').textContent=msg;
  });
  $('planDiaSalvar').addEventListener('click',()=>{if(!edicao)return;Object.assign(ctx.S.agenda,edicao.agenda);ctx.salvar();dlg.close();render(ctx);});
  $('semana').addEventListener('click',e=>{const b=e.target.closest('[data-ajustar-dia]');if(b)abrirEdicao(ctx,b.dataset.ajustarDia);});

  $('semAnt').addEventListener('click', () => { semIdx--; render(ctx); });
  $('semProx').addEventListener('click', () => { semIdx++; render(ctx); });

  $('recalc').addEventListener('click', () => {
    ctx.S.foco=$('foco').value;ctx.replanejar(); semIdx = 0; render(ctx);
    $('recalcMsg').textContent = 'Plano recalculado. Conclusões preservadas.';
  });
  $('atrasos').addEventListener('click', e => {
    const b = e.target.closest('button');
    if (!b) return;
    const tops = ctx.topicos();
    if (b.id === 'redistribuir') { if(!redistribuirAtrasados(ctx.S, tops, hoje()))ctx.replanejar();semIdx = 0; }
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
    const grip=e.target.closest('[data-plan-id]')?.querySelector('[data-plan-grip]');if(grip)grip.hidden=e.target.checked;
    ctx.salvar();
    atualizarResumo(ctx);
  });
  $('imprimir').addEventListener('click', () => {
    const S=ctx.S,P=planoAtual(ctx),vis=semana(P,semIdx);
    $('printTit').innerHTML=relatorioSemanal(S,P,vis,semIdx);
    if (ctx.modo === 'prototipo') { $('impMsg').textContent = 'Aqui no Claude a impressão é bloqueada. Abra o DizTudo no portal (pessoal.kovags.com/diztudo) e use este botão lá.'; return; }
    try { window.print(); } catch (e) { $('impMsg').textContent = 'O navegador não permitiu abrir a impressão. Use Ctrl+P (ou Compartilhar > Imprimir no celular).'; }
  });
}

function atualizarResumo(ctx,P=planoAtual(ctx),vis=semana(P,semIdx)){
  const blocos=vis.flatMap(d=>d.blocos), feitos=blocos.filter(b=>ctx.S.done[b.id]).length;
  $('kpis').innerHTML='<div><b>'+num(minutos(vis)/60)+'h</b>Planejadas na semana</div><div><b>'+feitos+'/'+blocos.length+'</b>Atividades concluídas</div>';
  $('printTit').innerHTML=relatorioSemanal(ctx.S,P,vis,semIdx);
}
export function render(ctx) {
  const S = ctx.S;
  const P = planoAtual(ctx);
  semIdx = Math.max(0, Math.min(semIdx, P.semanas - 1));
  const vis = semana(P, semIdx);
  rAtrasos(ctx, P.tops);
  atualizarResumo(ctx,P,vis);
  $('foco').value = S.foco || 'fraco';
  $('formula').textContent = FORMULAS[S.foco || 'fraco'];
  const I = ctx.incid();
  $('incSrc').textContent = I ? `Incidência calculada a partir de ${I.tot} itens classificados de ${I.np} provas reais.` : 'Incidência estimada pelo edital. Importe provas para refinar.';
  $('fase').textContent = (P.reta ? 'Reta final' : 'Construção de base') + (Object.keys(S.prof).length ? '' : ' · Domínio estimado pela autoavaliação');
  $('semLabel').textContent = vis.length ? `Semana ${semIdx + 1} de ${P.semanas} · ${dm(vis[0].dia)} a ${dm(vis[vis.length - 1].dia)}` : '';
  $('semAnt').disabled = semIdx <= 0;
  $('semProx').disabled = semIdx >= P.semanas - 1;
  $('semNota').textContent = S.prova ? '' : 'Sem data da prova · plano de 4 semanas.';
  $('semana').innerHTML = vis.map(d => diaHTML(S, d)).join('');
  renderConteudos(ctx);
  $('prioBody').innerHTML = [...P.tops].sort((a, b) => b.prio - a.prio).map(t => `<tr><td>${esc(t.t.nome)}${t.inc > 1.2 ? ' <span class="small mute">alta incidência</span>' : ''}</td><td><span class="dot" style="background:${cor(t.i)}"></span>${esc(t.d.nome)}</td><td class="n">${pct(t.p)}</td><td class="n">${t.prio.toFixed(2)}</td></tr>`).join('');
}
