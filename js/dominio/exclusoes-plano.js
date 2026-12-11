// Preferências exclusivamente do plano pessoal, por concurso/cargo.
import { ds } from './datas.js';
export function escopoPlano(S){
  return JSON.stringify([S.banca||'',S.alvo?.codigo||'',S.cargo||'',S.cargoAlvo||'']);
}
export function excluidosPlano(S){
  const valor=S.planoExcluidos?.[escopoPlano(S)];
  return new Set(Array.isArray(valor)?valor.filter(x=>typeof x==='string'):[]);
}
function gravar(S,ids){
  if(!S.planoExcluidos||typeof S.planoExcluidos!=='object'||Array.isArray(S.planoExcluidos))S.planoExcluidos={};
  const chave=escopoPlano(S);
  if(ids.size)S.planoExcluidos[chave]=[...ids];else delete S.planoExcluidos[chave];
}
export function retirarConteudo(S,top,h0){
  const ids=excluidosPlano(S);if(ids.has(top))return false;
  ids.add(top);gravar(S,ids);
  const hk=ds(h0);S.remanejados=S.remanejados||{};
  for(const [k,d] of Object.entries(S.agenda||{})){
    const removidos=d.blocos.filter(b=>b.top===top&&!S.done?.[b.id]);
    if(!removidos.length)continue;
    if(k<hk){for(const b of removidos)if(!S.remanejados[b.id])S.remanejados[b.id]='conteudo_retirado';}
    else S.agenda[k]={...d,parcial:true,blocos:d.blocos.filter(b=>b.top!==top||S.done?.[b.id])};
  }
  S.fila=(S.fila||[]).filter(b=>b.top!==top);
  return true;
}
export function reincluirConteudo(S,top){
  const ids=excluidosPlano(S);if(!ids.delete(top))return false;
  gravar(S,ids);return true;
}
// Remove só este bloco de um dia fixado, deixando tempo livre. Não exclui o conteúdo.
export function retirarAtividade(S,dia,id,h0){
  const a=S.agenda?.[dia],b=a?.blocos.find(x=>x.id===id);
  if(!b||S.done?.[id]||dia<ds(h0)||S.prova&&dia>=S.prova)return false;
  S.agenda[dia]={...a,blocos:a.blocos.filter(x=>x.id!==id)};
  return true;
}
