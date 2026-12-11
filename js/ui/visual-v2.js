// DizTudo 2.0: painel alimentado pelo estado real e pelas regras do planejador.
import { $, esc, pct } from './util.js';
import { gerarPlano, horasDoDia } from '../dominio/plano.js?v=26';
import { hoje, ds, somarDias } from '../dominio/datas.js';
import { listarLacunas, dominioMedido } from '../dominio/proficiencia.js';
const NOMES={inicio:'Visão geral',radar:'Radar DizTudo',edital:'Meus concursos',plano:'Plano DizTudo',questoes:'Questões',lacunas:'Revisão e lacunas',desempenho:'Desempenho',acervo:'Acervo',provas:'Provas reais',perfil:'Meu perfil',admin:'Administração',disciplina:'Disciplina'};
export const abaInicial=()=>Object.hasOwn(NOMES,location.hash.slice(1))?location.hash.slice(1):'inicio';
let menuAberto=false;
function menu(open){menuAberto=open;$('dtSide').classList.toggle('open',open);$('dtOverlay').hidden=!open;$('dtMenu').setAttribute('aria-expanded',String(open));}
export function montar(ctx){
  const root=document.documentElement;
  $('dtAdminGrupo').hidden=!ctx.admin;
  document.querySelector('.dt-nav [data-tab="admin"]').hidden=!ctx.admin;
  try{const v=localStorage.getItem('diztudo-tema-v2');if(v==='dark'||v==='light')root.dataset.theme=v;}catch{}
  $('dtTheme').addEventListener('click',()=>{const dark=root.dataset.theme==='dark'||(!root.dataset.theme&&matchMedia('(prefers-color-scheme: dark)').matches);root.dataset.theme=dark?'light':'dark';try{localStorage.setItem('diztudo-tema-v2',root.dataset.theme);}catch{}});
  $('dtMenu').addEventListener('click',()=>menu(!menuAberto));$('dtOverlay').addEventListener('click',()=>menu(false));
  document.addEventListener('keydown',e=>{if(e.key==='Escape'&&menuAberto){menu(false);$('dtMenu').focus();}});
  document.addEventListener('click',e=>{const b=e.target.closest('[data-tab], [data-go]');if(!b)return;const id=b.dataset.tab||b.dataset.go;if(!Object.hasOwn(NOMES,id))return;e.preventDefault();ctx.abrir(id);});
  window.addEventListener('hashchange',()=>{const id=abaInicial();if(id!==ctx.aba)ctx.abrir(id);});
  $('dtPerfDisc').addEventListener('click', e=>{const b=e.target.closest('[data-open-disc]');if(b)ctx.abrirDisciplina(Number(b.dataset.openDisc));});
}
export function navegar(ctx){
  $('dtCrumb').textContent=ctx.aba==='disciplina'?(ctx.S.disc[ctx.disciplinaIdx]?.nome||'Disciplina'):(NOMES[ctx.aba]||'DizTudo');
  $('dtDiscColor').hidden=ctx.aba!=='disciplina';
  if(location.hash!=='#'+ctx.aba)history.replaceState(null,'',location.pathname+location.search+'#'+ctx.aba);
  if(menuAberto)menu(false);window.scrollTo(0,0);
}
export function mapa(ctx){
  const dest={inicio:'dtMapHome',lacunas:'dtMapLacunas',desempenho:'dtMapPerf'}[ctx.aba];
  const node=$('dtMap');if(dest){$(dest).append(node);node.hidden=false;}else node.hidden=true;
  const has=ctx.S.disc.length>0;$('dtMapScroll').hidden=$('fig').hidden=$('figLeg').hidden=!has;$('dtMapEmpty').hidden=has;
}
const dur=m=>Math.floor(m/60)+'h'+(m%60?' '+String(m%60).padStart(2,'0'):'');
function dados(ctx){
  const S=ctx.S,tops=ctx.topicos(),h=hoje(),p=gerarPlano(S,tops,h,{atrasados:S.fila});
  const segunda=somarDias(h,-((h.getDay()+6)%7));let meta=0,feitos=0;
  for(let i=0;i<7;i++){const d=somarDias(segunda,i),k=ds(d);meta+=Math.round(horasDoDia(S,d).h*60);const bs=S.agenda[k]?.blocos||p.dias.find(x=>x.key===k)?.blocos||[];feitos+=bs.filter(b=>S.done[b.id]).reduce((a,b)=>a+Number(b.dur||0),0);}
  const registros=tops.map(t=>S.prof[t.id]).filter(Boolean),n=registros.reduce((a,r)=>a+Number(r.n||0),0),ok=registros.reduce((a,r)=>a+Number(r.ok||0),0);
  return {S,tops,p,meta,feitos,n,ok,lac:listarLacunas(S,tops).length,avaliados:registros.filter(r=>r.n>0).length};
}
function disciplinas(d){return d.S.disc.length?d.S.disc.map(x=>{const m=dominioMedido(d.S,d.tops,x);return '<div class="dt-progress"><div><span>'+esc(x.nome)+'</span><b>'+(m==null?'Sem respostas':pct(m))+'</b></div><div class="bar"><b style="width:'+(m==null?0:Math.round(m*100))+'%;background:var(--roxo2)"></b></div></div>';}).join(''):'<p class="mute">Nenhum edital aplicado.</p>';}
const set=(id,v)=>$(id).textContent=v;
const item=(title,sub,action)=>'<div class="dt-item"><span class="dt-square" aria-hidden="true">•</span><div><b>'+esc(title)+'</b><p>'+esc(sub)+'</p></div>'+(action?'<span class="dt-tag">'+esc(action)+'</span>':'')+'</div>';
let radarCarregado=false,radarPendente=false;
async function resumoRadar(ctx){
  if(radarCarregado||radarPendente)return;
  if(!ctx.api){set('dtRadar','Radar disponível no portal conectado à API.');return;}
  radarPendente=true;set('dtRadar','Consultando oportunidades…');
  try{const r=await ctx.api.chamar('GET','/radar/concursos?situacao=&pagina=1');const situ={indicio_pre_edital:'Indício pré-edital',situacao_a_verificar:'Situação a verificar',edital_publicado:'Edital publicado',cancelado:'Cancelado',suspenso:'Suspenso',revogado:'Revogado'};$('dtRadar').innerHTML=r.certames.slice(0,3).map(c=>item(c.orgao,c.titulo,situ[c.situacao]||'Situação a verificar')).join('')||'<p class="mute">Nenhuma oportunidade encontrada.</p>';radarCarregado=true;}catch(e){set('dtRadar',e.status===503?'Radar em homologação.':'Radar indisponível.');}finally{radarPendente=false;}
}
// Separação somente de apresentação; o estado original permanece intacto.
export function partesConcurso(S){
  const texto=String(S.cargo||S.alvo?.nome||'').trim();
  let orgao='', cargo=texto, especialidade='';
  const nome=String(S.alvo?.nome||'').trim(), alvo=String(S.cargoAlvo||'').trim();
  if(nome && texto.startsWith(nome+' – ')){orgao=nome;cargo=texto.slice(nome.length+3);}
  else if(alvo && texto.endsWith(' – '+alvo)){orgao=texto.slice(0,-alvo.length-3);cargo=alvo;}
  else if(!nome&&!alvo){
    const p=texto.split(/\s+[–—]\s+/);
    if(p.length>=3){orgao=p.shift();cargo=p.join(' – ');}
  }
  if(orgao){const p=cargo.split(/\s+[–—]\s+/);cargo=p.shift();especialidade=p.join(' – ');}
  return {orgao,cargo:cargo||'Escolha seu concurso',especialidade};
}
export function inicio(ctx){
  const d=dados(ctx),S=d.S,partes=partesConcurso(S);set('dtAlvo',partes.cargo);set('dtAlvoOrgao',partes.orgao);$('dtAlvoOrgao').hidden=!partes.orgao;set('dtAlvoEspecialidade',partes.especialidade);$('dtAlvoEspecialidade').hidden=!partes.especialidade;set('dtDias',d.p.falta==null?'–':Math.max(0,d.p.falta));set('dtDiasNote',S.alvo?.modo==='realizados'?'dias até a data-alvo':'dias até a prova');
  const b=$('dtContinue');b.dataset.go=S.disc.length?'plano':'edital';b.textContent=S.disc.length?'Continuar estudando →':'Escolher concurso →';
  set('dtHoras',dur(d.feitos));set('dtHorasNote','Disponibilidade semanal: '+dur(d.meta));set('dtRespostas',d.n);set('dtAcertos',d.n?Math.round(100*d.ok/d.n)+'%':'–');set('dtLacunas',d.lac);
  const blocos=d.p.dias[0]?.blocos||[];$('dtAgenda').innerHTML=blocos.length?blocos.map(b=>item(b.t.d.nome,b.t.t.nome+' · '+b.dur+' min',S.done[b.id]?'Concluído':b.tipo)).join(''):'<p class="mute">'+(S.disc.length?'Nenhum bloco previsto para hoje.':'Selecione um concurso.')+'</p>';
  resumoRadar(ctx);
}
export function desempenho(ctx){
  const d=dados(ctx);const m=[['Taxa de acerto',d.n?Math.round(100*d.ok/d.n)+'%':'–'],['Questões respondidas',d.n],['Tópicos avaliados',d.avaliados],['Lacunas',d.lac]];
  $('dtPerfMetrics').innerHTML=m.map(([t,v])=>'<div class="dt-card dt-metric"><div class="dt-label">'+t+'</div><strong>'+v+'</strong></div>').join('');
  $('dtPerfDisc').innerHTML=d.S.disc.length?d.S.disc.map((x,i)=>{const m=dominioMedido(d.S,d.tops,x);return '<button type="button" class="dt-disc-row" data-open-disc="'+i+'"><span>'+esc(x.nome)+'</span><b>'+(m==null?'–':pct(m))+'</b><span aria-hidden="true">›</span></button>';}).join(''):'<button class="btn alt" data-go="edital" type="button">Selecionar concurso</button>';
}
