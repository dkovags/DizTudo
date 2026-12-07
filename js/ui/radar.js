// Radar de concursos: pesquisa e histórico documental; nenhuma chamada a IA.
import { $ } from './util.js';
const el=(tag,text,cls)=>{const e=document.createElement(tag);if(text!==undefined)e.textContent=text;if(cls)e.className=cls;return e;};
const link=(text,url)=>{const a=el('a',text);a.href=url;a.target='_blank';a.rel='noopener noreferrer';return a;};
let pagina=1,carregado=false,seq=0;
async function buscar(ctx,mais=false){
  if(!ctx.api)return;
  const token=++seq;if(!mais){pagina=1;$('radarResultados').replaceChildren();}
  $('radarMais').hidden=true;$('radarMsg').textContent='Consultando…';
  try{
    const q=new URLSearchParams({q:$('radarQ').value,cargo:$('radarCargo').value,pagina:String(pagina)});
    const r=await ctx.api.chamar('GET','/radar/concursos?'+q);
    if(token!==seq)return;
    for(const c of r.certames){
      const box=el('article',undefined,'note');
      box.append(el('h3',c.orgao+(c.uf?' · '+c.uf:'')),el('p',c.titulo),el('p','Última publicação: '+(c.ultima_publicacao||'Não informada'),'small mute'));
      const b=el('button','Ver cargos e documentos','btn alt');b.type='button';
      const det=el('div');det.hidden=true;
      b.addEventListener('click',async()=>{if(!det.hidden){det.hidden=true;return;}det.hidden=false;det.textContent='Consultando…';
        try{const d=await ctx.api.chamar('GET','/radar/concursos/'+c.id);det.replaceChildren();
          for(const a of d.atos){
            det.append(el('h4',(a.publicado_em||'Data não informada')+' · '+a.tipo.replaceAll('_',' ')),el('p',a.titulo));
            if(a.banca)det.append(el('p','Fornecedor informado no PNCP: '+a.banca));
            if(a.processo)det.append(el('p','Processo: '+a.processo));
            det.append(link('Ato na fonte oficial',a.url));
            det.append(el('h4','Cargos e especialidades'));
            if(!a.cargos.length)det.append(el('p','Não identificados neste ato.'));
            for(const k of a.cargos){const row=el('div',undefined,'note');row.append(el('strong',[k.cargo,k.area,k.especialidade].filter(Boolean).join(' — ')),el('p','Confiabilidade: '+k.confiabilidade),el('p',k.evidencia,'small mute'));if(k.vagas!==null)row.append(el('p','Vagas: '+k.vagas));det.append(row);}
            det.append(el('h4','Documentos oficiais'));
            if(!a.documentos.length)det.append(el('p','Nenhum anexo localizado.'));
            for(const f of a.documentos){const row=el('p');row.append(el('strong',f.nome+' · '+f.estado),document.createTextNode(' — '),link('Fonte oficial',f.url));
              if(f.estado==='armazenado')row.append(document.createTextNode(' · '),link('Baixar cópia preservada',ctx.api.base+'/radar/documentos/'+f.id));
              det.append(row);}
          }
        }catch(e){det.textContent=e.message;}
      });box.append(b,det);$('radarResultados').append(box);
    }
    $('radarMsg').textContent=!mais&&!r.certames.length?'Nenhum registro encontrado.':'';
    $('radarMais').hidden=!r.mais;carregado=true;
  }catch(e){if(token===seq)$('radarMsg').textContent=e.message;}
}
export function montar(ctx){
  $('radarBuscar').addEventListener('click',()=>buscar(ctx));
  $('radarMais').addEventListener('click',()=>{pagina++;buscar(ctx,true);});
}
export function render(ctx){
  if(!ctx.api){$('radarMsg').textContent='Radar disponível no portal conectado à API.';$('radarBuscar').disabled=true;return;}
  if(!carregado)buscar(ctx);
}
