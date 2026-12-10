// Aba 1: edital e banca.
import { $, esc, linkSeguro } from './util.js';
import { BANCAS } from '../dominio/bancas.js';
import { parseEdital, contarTopicos, buscarEditais } from '../dominio/edital.js';
import { isoParaBR, hoje } from '../dominio/datas.js';
import { escolherConcurso } from '../dominio/alvo.js';
import { EDITAIS, EXEMPLO } from '../dados/catalogo.js';
import { lerTexto, semTexto } from '../servicos/pdf.js';
import * as acervo from './acervo.js?v=13';
import * as incidencia from './incidencia.js';
import * as resumos from './resumos.js';

let rascunho=null, token=0, fonteAcervo=null;
function listaDisciplinas(node, ds){
  node.innerHTML=ds.map(d=>'<details class="mc-disc"><summary><span>'+esc(d.nome)+'</span><small>'+d.top.length+' tópicos</small></summary><ul>'+d.top.map(t=>'<li>'+esc(t.nome)+'</li>').join('')+'</ul></details>').join('');
}
function mostrarPainel(ctx){
  const S=ctx.S, ativo=!!S.disc.length;
  $('mcAtivo').hidden=!ativo;$('mcVazio').hidden=ativo;
  $('mcCargo').textContent=S.cargo||S.alvo?.nome||'Concurso-alvo';
  $('mcMeta').textContent=[BANCAS[S.banca]?.nome,S.prova?(S.alvo?.modo==='realizados'?'Meta: ':'Prova: ')+isoParaBR(S.prova):'Data a definir'].filter(Boolean).join(' · ');
  $('mcDisciplinas').textContent=S.disc.length;$('mcTopicos').textContent=contarTopicos(S.disc);
  if(!$('mcConteudo').open)listaDisciplinas($('mcLista'),S.disc);
  const link=S.link||S.alvo?.editalUrl||'';$('mcOriginal').hidden=!linkSeguro(link);
  if(linkSeguro(link))$('mcOriginal').href=link;
}
function fluxo(ctx,modo){
  $('mcFluxo').hidden=!modo;$('mcOrigens').hidden=modo!=='menu';
  $('mcBusca').hidden=modo!=='busca';$('mcImport').hidden=modo!=='import';$('mcRevisao').hidden=modo!=='revisao';
  if(modo){$('mcTitulo').textContent=({menu:'Adicionar concurso',busca:'Buscar concurso',import:'Importar edital',revisao:rascunho?.editar?'Configurar preparação':'Iniciar preparação'})[modo];if(ctx.aba==='edital')$('mcFluxo').scrollIntoView({block:'start',behavior:'auto'});}
}
function novoRascunho(ctx,editar=false){
  ++token;fonteAcervo=null;ctx.editalAcervo=null;
  const S=ctx.S;
  rascunho={editar,orgao:editar?(S.alvo?.nome||''):'',alvo:editar?S.alvo:null,cargo:editar?S.cargo:'',banca:S.banca,prova:editar?S.prova:'',link:editar?S.link:'',cargoAlvo:editar?S.cargoAlvo:'',prog:editar?S.prog:''};
  for(const id of ['cargo','banca','prova','link','cargoAlvo','prog'])$(id).value=rascunho[id]||'';
  $('bruto').value='';$('arq').value='';$('arqMsg').textContent='';$('mcImportMsg').textContent='';$('extrMsg').textContent='';$('editalMsg').textContent='';
  $('mcCargoOpcoes').hidden=true;$('mcCargoManual').hidden=true;$('mcTexto').open=false;$('mcAvancado').open=false;$('mcDetalhesPrograma').open=false;
  $('provaRot').textContent=rascunho.alvo?.modo==='realizados'?'Data-alvo':'Data da prova';
  $('arqBtn').disabled=false;$('extrair').disabled=false;$('mcConfirmarCargo').disabled=false;rLink();estadoAplicar(ctx);
}
function estadoAplicar(ctx) {
  const S = ctx.S;
  const ds=parseEdital($('prog').value,S.disc);
  $('aplicar').disabled=!ds.length;
  $('aplicar').textContent=rascunho?.editar?'Salvar alterações':'Iniciar preparação';
  const completo=$('cargo').value.trim(), cargoAlvo=$('cargoAlvo').value.trim();
  let orgao=rascunho?.orgao||rascunho?.alvo?.nome||'', cargo=completo;
  if(orgao&&completo.startsWith(orgao+' – '))cargo=completo.slice(orgao.length+3);
  else if(!orgao&&cargoAlvo&&completo.endsWith(' – '+cargoAlvo)){orgao=completo.slice(0,-cargoAlvo.length-3);cargo=cargoAlvo;}
  if(orgao&&cargo===orgao)orgao='';
  $('mcResumoOrgao').textContent=orgao;
  $('mcResumoCargo').textContent=cargo||'Cargo a definir';
  $('mcResumoBanca').textContent=BANCAS[$('banca').value]?.nome||'A definir';
  $('mcResumoDataRot').textContent=rascunho?.alvo?.modo==='realizados'?'Data-alvo':'Data da prova';
  $('mcResumoData').textContent=$('prova').value?isoParaBR($('prova').value):'A definir';
  $('mcResumoDisc').textContent=ds.length;$('mcResumoTop').textContent=contarTopicos(ds);
  const link=$('link').value.trim();
  $('mcResumoOriginal').hidden=!linkSeguro(link);
  if(linkSeguro(link))$('mcResumoOriginal').href=link;
  $('irPerfil').hidden=true;
  listaDisciplinas($('mcPrev'),ds);
  $('mcPrev').querySelectorAll('.mc-disc small').forEach((n,i)=>{n.textContent+=' · '+ds[i].q+' questões';});
}

function resumo(disc) {
  return `${disc.length} disciplinas, ${contarTopicos(disc)} tópicos`;
}

function rBusca() {
  const r = buscarEditais(EDITAIS, BANCAS, $('buscaEd').value);
  $('buscaRes').innerHTML = r.length
    ? r.map(e => `<div class="blk" style="grid-template-columns:1fr auto"><span><b>${esc(e.orgao)}</b> – ${esc(e.cargo)}<br><span class="k">${esc(BANCAS[e.banca].nome)} · prova em ${isoParaBR(e.prova)} · ${esc(e.situacao)} · <a href="${esc(e.fonte)}" target="_blank" rel="noopener">edital oficial</a></span></span><button class="btn" type="button" data-ed="${esc(e.id)}">Usar</button></div>`).join('')
    : '<p class="small mute">Nenhum edital com esses termos no catálogo.</p>';
}

function rLink() {
  const u = $('link').value.trim(), ok = linkSeguro(u);
  $('abrirLink').href = ok ? u : '#';
  $('abrirLink').setAttribute('aria-disabled', !ok);
  $('abrirLink').style.opacity = ok ? 1 : 0.45;
}

export function montar(ctx) {
  const S = () => ctx.S;
  $('banca').innerHTML = Object.entries(BANCAS).map(([k, b]) => `<option value="${k}">${b.nome}</option>`).join('');
  $('cargo').value = S().cargo; $('banca').value = S().banca; $('prova').value = S().prova; $('prog').value = S().prog;
  $('link').value = S().link || ''; $('cargoAlvo').value = S().cargoAlvo || '';
  if (!S().disc.length && S().prog) { S().disc = parseEdital(S().prog); ctx.salvar(); }

  $('exemplo').hidden=ctx.modo!=='prototipo';
  $('mcAdicionar').addEventListener('click',()=>{novoRascunho(ctx);fluxo(ctx,'menu');});
  $('mcComecar').addEventListener('click',()=>$('mcAdicionar').click());
  $('mcCancelar').addEventListener('click',()=>{novoRascunho(ctx);fluxo(ctx,null);});
  $('mcAcervo').addEventListener('click',()=>fluxo(ctx,'busca'));
  $('mcImportar').addEventListener('click',()=>fluxo(ctx,'import'));
  $('mcEditar').addEventListener('click',()=>{novoRascunho(ctx,true);fluxo(ctx,'revisao');});
  $('mcManual').addEventListener('click',()=>{fluxo(ctx,'revisao');$('mcAvancado').open=true;});
  $('mcConteudo').addEventListener('toggle',()=>{if($('mcConteudo').open)listaDisciplinas($('mcLista'),ctx.S.disc);});

  ['cargo','banca','prova'].forEach(id=>$(id).addEventListener('input',()=>estadoAplicar(ctx)));
  $('prog').addEventListener('input', () => {
    estadoAplicar(ctx);
    if (!$('aplicar').disabled) $('editalMsg').textContent = 'Alterações não aplicadas.';
  });
  $('irPerfil').addEventListener('click', () => { ctx.abrir('perfil'); window.scrollTo({ top: 0, behavior: 'smooth' }); });

  $('aplicar').addEventListener('click', () => {
    const d = parseEdital($('prog').value, S().disc);
    if (!d.length) { $('editalMsg').textContent = 'Formato inválido. Confira o conteúdo programático.'; return; }
    if(!$('cargo').value.trim()){$('editalMsg').textContent='Informe o cargo.';$('mcAvancado').open=true;$('cargo').focus();return;}
    Object.assign(S(), { prog: $('prog').value, cargo: $('cargo').value.trim(), banca: $('banca').value, prova: $('prova').value, disc: d, alvo:rascunho?.alvo||null, link:$('link').value.trim(), cargoAlvo:$('cargoAlvo').value.trim() });
    ++token;ctx.replanejar();fluxo(ctx,null);$('mcConteudo').open=false;ctx.render(); estadoAplicar(ctx);
  });

  $('exemplo').addEventListener('click', () => {
    $('prog').value = EXEMPLO;
    if (!$('cargo').value) $('cargo').value = 'Analista Judiciário – Área Judiciária (exemplo)';
    $('editalMsg').textContent = 'Exemplo pronto. Aplique o edital.';
    estadoAplicar(ctx);
  });

  $('buscaEd').addEventListener('input', rBusca);
  $('buscaRes').addEventListener('click', ev => {
    const b = ev.target.closest('[data-ed]');
    const e = b && EDITAIS.find(x => x.id === b.dataset.ed);
    if (!e) return;
    novoRascunho(ctx);
    rascunho.orgao=e.orgao;
    $('cargo').value=e.orgao+' – '+e.cargo;$('cargoAlvo').value=e.cargo;$('banca').value=e.banca;$('prova').value=e.prova;$('prog').value=e.prog;$('link').value=linkSeguro(e.fonte)?e.fonte:'';
    rLink();estadoAplicar(ctx);fluxo(ctx,'revisao');
  });

  // Carregar o edital: link de referência e leitura do PDF no navegador.
  $('link').addEventListener('input',rLink);
  $('abrirLink').addEventListener('click', e => { if (!linkSeguro($('link').value.trim())) e.preventDefault(); });
  $('arqBtn').addEventListener('click', () => $('arq').click());
  $('arq').addEventListener('change', async () => {
    const f = $('arq').files[0];
    if (!f) return;
    const atual=++token;fonteAcervo=null;ctx.editalAcervo=null;
    $('arqBtn').disabled = true;
    try {
      const txt = await lerTexto(f, (i, n) => { if(atual===token)$('arqMsg').textContent = `Lendo página ${i} de ${n}…`; });
      if(atual!==token)return;
      if (semTexto(txt)) throw { code: 'vazio' };
      $('bruto').value = txt;
      $('arqMsg').textContent = f.name;
      await identificar(ctx,atual);
    } catch (e) {
      if(atual===token)$('arqMsg').textContent = e && e.code === 'vazio' ? 'PDF sem texto. Envie uma versão pesquisável.' : 'Não consegui ler o arquivo.';
    }
    if(atual===token){$('arqBtn').disabled = false; $('arq').value = '';}
  });

  $('bruto').addEventListener('input',()=>{fonteAcervo=null;ctx.editalAcervo=null;});
  $('extrair').addEventListener('click',()=>identificar(ctx,++token));
  $('mcConfirmarCargo').addEventListener('click',()=>{
    const v=$('mcCargoSelect').value;
    if(v==='__manual__'){$('mcCargoManual').hidden=false;$('mcCargoSelect').value='';$('cargoAlvo').focus();return;}
    const cargo=v||$('cargoAlvo').value.trim();
    if(!cargo){$('mcImportMsg').textContent='Selecione ou informe o cargo.';return;}
    $('cargoAlvo').value=cargo;
    if(fonteAcervo&&!$('bruto').value.trim())lerAcervo(ctx,++token);else extrair(ctx,++token);
  });
  ctx.selecionarAcervo=async(c,modo,dias,cargoFiltro)=>{
    novoRascunho(ctx);fluxo(ctx,'import');
    fonteAcervo={c,modo,dias};
    $('link').value=linkSeguro(c.editalUrl)?c.editalUrl:'';rLink();
    const cargos=[...new Set((c.cargos||[]).filter(x=>typeof x==='string'&&x.trim()))];
    if(cargos.length>1){opcoesCargo(cargos);return;}
    $('cargoAlvo').value=cargos[0]||String(cargoFiltro||'').trim();
    await lerAcervo(ctx,++token);
  };

  acervo.montar(ctx);
  incidencia.montar(ctx);
  resumos.montar(ctx);
  rBusca(); rLink(); estadoAplicar(ctx);
}

/**
 * Preenche o conteúdo programático a partir da estrutura do edital (extraída pela IA ou já gravada no acervo):
 * {cargo, banca, dataProva, disciplinas:[{nome, bloco, nomeBloco, questoes, topicos}]}. Devolve false se vier vazia.
 */
function opcoesCargo(cargos){
  $('mcCargoOpcoes').hidden=false;$('mcCargoManual').hidden=true;
  $('mcCargoSelect').replaceChildren(new Option('Selecione o cargo',''),...cargos.map(c=>new Option(c,c)),new Option('Outro cargo','__manual__'));
  $('mcImportMsg').textContent='Selecione o cargo para continuar.';
}
async function identificar(ctx,atual){
  const txt=$('bruto').value.trim();
  if(!txt)return;
  if(!ctx.ia.disponivel){$('mcImportMsg').textContent='IA indisponível. Preencha manualmente.';return;}
  $('mcImportMsg').textContent='Identificando cargos…';
  try{
    const cargos=await ctx.ia.listarCargosEdital(txt);
    if(atual!==token)return;
    if(cargos.length===1){$('cargoAlvo').value=cargos[0];await extrair(ctx,atual);}
    else {opcoesCargo(cargos);if(!cargos.length){$('mcCargoManual').hidden=false;$('mcImportMsg').textContent='Informe o cargo do edital.';}}
  }catch(e){if(atual===token){opcoesCargo([]);$('mcCargoManual').hidden=false;$('mcImportMsg').textContent='Informe o cargo do edital.';}}
}
async function lerAcervo(ctx,atual){
  const {c,modo,dias}=fonteAcervo;
  const cargo=$('cargoAlvo').value.trim();
  const r=escolherConcurso(c,modo,{hoje:hoje(),dias,cargoFiltro:cargo,bancas:BANCAS});
  rascunho.alvo=r.alvo;rascunho.orgao=c.nome;
  $('cargo').value=r.cargo;$('banca').value=r.banca||ctx.S.banca;$('prova').value=r.prova||'';$('cargoAlvo').value=cargo;$('provaRot').textContent=modo==='realizados'?'Data-alvo':'Data da prova';
  $('mcImportMsg').textContent='Lendo edital…';
  if(!c.edital){$('mcImportMsg').textContent='Edital não disponível no acervo. Envie o PDF.';return;}
  try{
    const e=await ctx.api.chamar('GET','/acervo/editais/'+encodeURIComponent(c.edital)+(cargo?'?cargo='+encodeURIComponent(cargo):''));
    if(atual!==token)return;
    $('bruto').value=e.texto||'';
    if(e.estrutura&&aplicarEstrutura(ctx,e.estrutura))return;
    if(!cargo)await identificar(ctx,atual);
    else if(ctx.ia.disponivel)await extrair(ctx,atual);
    else $('mcImportMsg').textContent='IA indisponível. Preencha manualmente.';
  }catch(e){if(atual===token)$('mcImportMsg').textContent='Não foi possível ler o edital. Envie o PDF.';}
}
async function extrair(ctx,atual){
  const txt=$('bruto').value.trim(),cargo=$('cargoAlvo').value.trim();
  if(!txt||!ctx.ia.disponivel){$('mcImportMsg').textContent='Envie o edital ou preencha manualmente.';return;}
  $('mcImportMsg').textContent='Organizando conteúdo programático…';$('extrair').disabled=true;$('mcConfirmarCargo').disabled=true;
  try{
    const r=await ctx.ia.extrairEdital(txt,cargo);
    if(atual!==token)return;
    if(!aplicarEstrutura(ctx,r))throw Error('Estrutura vazia');
    // Extração é rascunho privado até a confirmação; não grava estrutura compartilhada automaticamente.
  }catch(e){if(atual===token)$('mcImportMsg').textContent='Não foi possível organizar o edital. Tente novamente ou preencha manualmente.';}
  finally{if(atual===token){$('extrair').disabled=false;$('mcConfirmarCargo').disabled=false;}}
}
export function aplicarEstrutura(ctx,r){
  const ds=Array.isArray(r?.disciplinas)?r.disciplinas:[];
  const prog=ds.filter(d=>d?.nome&&Array.isArray(d.topicos)&&d.topicos.some(t=>String(t).trim())).map(d=>String(d.nome).replace(/[|:\n]/g,' ')+' | '+(parseInt(d.questoes)>0?parseInt(d.questoes):10)+': '+d.topicos.map(t=>String(t).replace(/[;\n]/g,',')).join('; ')).join('\n');
  if(!parseEdital(prog).length)return false;
  $('prog').value=prog;
  if(r.cargo)$('cargo').value=rascunho?.alvo?.nome?rascunho.alvo.nome+' – '+String(r.cargo):String(r.cargo);
  if(BANCAS[r.banca])$('banca').value=r.banca;
  if(rascunho?.alvo?.modo!=='realizados'&&/^\d{4}-\d\d-\d\d$/.test(r.dataProva||''))$('prova').value=r.dataProva;
  estadoAplicar(ctx);fluxo(ctx,'revisao');
  $('editalMsg').textContent=ds.some(d=>!(parseInt(d.questoes)>0))?'O número de questões de algumas disciplinas é estimado.':'';
  return true;
}
export function aoMudarIA(ctx){$('extrair').hidden=$('iaBox').hidden=!ctx.ia.disponivel;}
export function render(ctx){acervo.render(ctx);mostrarPainel(ctx);}
