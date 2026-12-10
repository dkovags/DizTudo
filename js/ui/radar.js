// Radar DizTudo: pesquisa e histórico documental; nenhuma chamada a IA.
import { $ } from './util.js';
const el=(tag,text,cls)=>{const e=document.createElement(tag);if(text!==undefined)e.textContent=text;if(cls)e.className=cls;return e;};
const link=(text,url)=>{const a=el('a',text);try {const u=new URL(url,location.href);if(u.protocol!=='https:')throw new Error('Protocolo inválido');a.href=u.href;}catch{return el('span',text+' (endereço indisponível)');}a.target='_blank';a.rel='noopener noreferrer';return a;};
const situacoes={indicio_pre_edital:'Indícios recentes de pré-edital',situacao_a_verificar:'Situação a verificar',edital_publicado:'Edital publicado',suspenso:'Suspenso',cancelado:'Cancelado',revogado:'Revogado'};
const estados={armazenado:'Cópia preservada',pendente:'Download pendente',falha:'Download indisponível',nao_pdf:'Formato ainda não suportado'};
let pagina=1,carregado=false,seq=0;
async function buscar(ctx,mais=false){
  if(!ctx.api)return;
  const token=++seq;if(!mais){pagina=1;$('radarResultados').replaceChildren();}
  $('radarMais').hidden=true;$('radarMsg').textContent='Consultando…';
  try{
    const q=new URLSearchParams({q:$('radarQ').value,cargo:$('radarCargo').value,situacao:$('radarSituacao').value,pagina:String(pagina)});
    const r=await ctx.api.chamar('GET','/radar/concursos?'+q);
    if(token!==seq)return;
    for(const c of r.certames){
      const box=el('article',undefined,'note');
      box.append(el('h3',c.orgao+(c.uf?' · '+c.uf:'')),el('p',c.titulo),el('p',situacoes[c.situacao]||'Situação a verificar','small'),el('p','Última evidência: '+(c.data_evidencia||'Não informada'),'small mute'));
      const b=el('button','Ver cargos e documentos','btn alt');b.type='button';
      const det=el('div');det.hidden=true;
      b.addEventListener('click',async()=>{if(!det.hidden){det.hidden=true;return;}det.hidden=false;det.textContent='Consultando…';
        try{const d=await ctx.api.chamar('GET','/radar/concursos/'+c.id);det.replaceChildren();
          for(const a of d.atos){
            det.append(el('h4',(a.publicado_em?('Publicado: '+a.publicado_em):a.data_ato?('Data do ato: '+a.data_ato):'Data não informada')+' · '+a.tipo.replaceAll('_',' ')),el('p',a.titulo));
            if(a.banca)det.append(el('p',(a.tipo==='contrato_publicado'?'Fornecedor informado: ':'Banca indicada no ato: ')+a.banca));
            if(a.processo)det.append(el('p','Processo: '+a.processo));
            det.append(link('Ato na fonte oficial',a.url));
            det.append(el('h4','Cargos e especialidades'));
            if(!a.cargos.length)det.append(el('p','Não identificados neste ato.'));
            for(const k of a.cargos){const row=el('div',undefined,'note');row.append(el('strong',[k.cargo,k.area,k.especialidade].filter(Boolean).join(' — ')),el('p','Confiabilidade: '+k.confiabilidade),el('p',k.evidencia,'small mute'));if(k.vagas!=null)row.append(el('p','Vagas: '+k.vagas));if(k.cadastro_reserva!=null)row.append(el('p','Cadastro reserva: '+k.cadastro_reserva));if(k.jornada)row.append(el('p','Jornada: '+k.jornada));if(k.escolaridade)row.append(el('p','Escolaridade: '+k.escolaridade));if(k.localidade)row.append(el('p','Lotação: '+k.localidade));if(k.remuneracao!=null)row.append(el('p','Remuneração: R$ '+k.remuneracao));det.append(row);}
            det.append(el('h4','Documentos oficiais'));
            if(!a.documentos.length)det.append(el('p','Nenhum anexo localizado.'));
            for(const f of a.documentos){const row=el('p');row.append(el('strong',f.nome+' · '+(estados[f.estado]||f.estado)),document.createTextNode(' — '),link('Fonte oficial',f.url));
              if(f.estado==='armazenado')row.append(document.createTextNode(' · '),link('Baixar cópia preservada',ctx.api.base+'/radar/documentos/'+f.id));
              det.append(row);if(f.versoes?.length>1){const v=el('details');v.append(el('summary','Versões preservadas ('+f.versoes.length+')'));for(const item of f.versoes){const p=el('p');p.append(link((item.coletado_em||'Versão')+' · '+item.sha256.slice(0,12),ctx.api.base+'/radar/documentos/'+f.id+'?sha256='+encodeURIComponent(item.sha256)));v.append(p);}det.append(v);}}
          }
        }catch(e){det.textContent=e.message;}
      });box.append(b,det);$('radarResultados').append(box);
    }
    $('radarMsg').textContent=!mais&&!r.certames.length?'Nenhum registro encontrado.':'';
    $('radarMais').hidden=!r.mais;carregado=true;
  }catch(e){if(token===seq)$('radarMsg').textContent=e.message;}
}
export function montar(ctx){
  $('radarSituacao').addEventListener('change',()=>buscar(ctx));
  $('radarBuscar').addEventListener('click',()=>buscar(ctx));
  $('radarMais').addEventListener('click',()=>{pagina++;buscar(ctx,true);});
}
export function render(ctx){
  if(!ctx.api){$('radarMsg').textContent='Radar DizTudo disponível no portal conectado à API.';$('radarBuscar').disabled=true;return;}
  if(!carregado)buscar(ctx);
}
