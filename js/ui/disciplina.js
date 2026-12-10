// Detalhamento progressivo: somente tópicos reais do edital e indicadores registrados.
import { $, esc, pct, cor, linkSeguro } from './util.js';
import { listarLacunas, dominioMedido, erroMaisComum } from '../dominio/proficiencia.js';
import { ERROS } from '../dominio/bancas.js';
import { proxAula } from '../dominio/material.js';
import { gerarPlano, TIPOS } from '../dominio/plano.js';
import { hoje } from '../dominio/datas.js';

export function montar(ctx){
  $('dtDiscBack').addEventListener('click',()=>ctx.abrir(ctx.disciplinaOrigem||'desempenho'));
  $('dtDiscFilter').addEventListener('change',()=>render(ctx));
  $('dtDiscTopics').addEventListener('click',e=>{const b=e.target.closest('[data-praticar]');if(b)ctx.praticarTopico(b.dataset.praticar);});
}
export function render(ctx){
  const d=ctx.S.disc[ctx.disciplinaIdx];if(!d)return;
  const S=ctx.S,all=ctx.topicos(),tops=all.filter(t=>t.d===d);
  const lac=new Set(listarLacunas(S,tops).map(t=>t.id));
  const med=dominioMedido(S,tops,d);
  const n=tops.reduce((a,t)=>a+Number(S.prof[t.id]?.n||0),0),ok=tops.reduce((a,t)=>a+Number(S.prof[t.id]?.ok||0),0);
  const plano=gerarPlano(S,all,hoje(),{atrasados:S.fila});
  const revisoes=(plano.dias[0]?.blocos||[]).filter(b=>b.t.d===d&&!S.done[b.id]&&[TIPOS.revisao,TIPOS.vespera].includes(b.tipo));
  const min=revisoes.reduce((a,b)=>a+b.dur,0);
  $('dtDiscTitle').textContent=d.nome;$('dtDiscColor').style.background=cor(ctx.disciplinaIdx);
  const metricas=[['Domínio medido',med==null?'–':pct(med)],['Lacunas',lac.size],['Questões respondidas',n],['Taxa de acerto',n?pct(ok/n):'–']];
  if(revisoes.length)metricas.push(['Revisões de hoje',revisoes.length],['Tempo de revisão',min+' min']);
  $('dtDiscMetrics').innerHTML=metricas.map(([k,v])=>'<div class="dt-card dt-metric"><div class="dt-label">'+k+'</div><strong>'+v+'</strong></div>').join('');
  const filtro=$('dtDiscFilter').value;
  const avaliado=t=>Number(S.prof[t.id]?.n||0)>0;
  const ts=tops.filter(t=>filtro==='todos'||filtro==='lacunas'&&lac.has(t.id)||filtro==='avaliados'&&avaliado(t)||filtro==='nao-avaliados'&&!avaliado(t));
  ts.sort((a,b)=>Number(lac.has(b.id))-Number(lac.has(a.id))||Number(avaliado(b))-Number(avaliado(a))||(avaliado(a)&&avaliado(b)?a.p-b.p:b.prio-a.prio));
  $('dtDiscTopics').innerHTML=ts.length?ts.map(t=>{
    const P=S.prof[t.id],medido=avaliado(t),v=medido?Math.max(0,Math.min(100,Math.round(t.p*100))):0,crit=lac.has(t.id);
    const aula=proxAula(S,t.id),erro=medido?ERROS[erroMaisComum(P)]:null;
    const material=aula&&linkSeguro(aula.link)?'<a class="btn alt" href="'+esc(aula.link)+'" target="_blank" rel="noopener noreferrer">Estudar material ↗</a>':aula?'<p class="small mute">Material: '+esc(aula.titulo)+'</p>':'';
    return '<article class="dt-card dt-topic'+(crit?' dt-topic-critical':'')+'"><div class="dt-topic-head"><h3>'+esc(t.t.nome)+'</h3><strong aria-label="Domínio medido">'+(medido?v+'%':'–')+'</strong></div>'+(medido?'<div class="bar" role="img" aria-label="Domínio '+v+'%"><b style="width:'+v+'%;background:'+(crit?'var(--red)':'var(--dt-accent)')+'"></b></div>':'')+'<p class="small mute">'+(medido?P.n+' respostas · '+P.ok+' acertos':'Ainda não avaliado')+(crit?' · Revisão prioritária':'')+(erro?' · '+esc(erro):'')+'</p><div class="dt-topic-actions"><button class="btn '+(crit?'red':'alt')+'" type="button" data-praticar="'+esc(t.id)+'">'+(crit?'Revisar com questões':'Resolver questões')+'</button>'+material+'</div></article>';
  }).join(''):'<div class="dt-empty"><p>Nenhum assunto neste filtro.</p><button type="button" class="btn alt" id="dtVerTodos">Ver todos os assuntos</button></div>';
  $('dtVerTodos')?.addEventListener('click',()=>{$('dtDiscFilter').value='todos';render(ctx);});
}
