// Edição dos dias já fixados. Sem alterar a fila, o desempenho ou as atividades concluídas.
import { ds, deISO, diasEntre } from './datas.js';
import { horasDoDia, TIPOS, JANELA_FIXA } from './plano.js';
export function diasEditaveis(S,h0){
  return Object.keys(S.agenda||{}).filter(k=>k>=ds(h0)&&diasEntre(h0,deISO(k))<JANELA_FIXA&&(!S.prova||k<S.prova)).sort();
}
export function copiarAgenda(S,h0){
  return Object.fromEntries(diasEditaveis(S,h0).map(k=>[k,{...S.agenda[k],blocos:S.agenda[k].blocos.map(b=>({...b}))}]));
}
export function moverAtividade(S,agenda,origem,id,destino){
  const a=agenda[origem],b=agenda[destino],at=a?.blocos.find(x=>x.id===id);
  if(!a||!b||!at||origem===destino||S.done?.[id])return 'Escolha uma atividade pendente e outro dia.';
  if(at.tipo===TIPOS.vespera||S.prova&&diasEntre(deISO(destino),deISO(S.prova))===1)return 'A revisão da véspera não pode ser remanejada.';
  const cap=Math.round(horasDoDia(S,deISO(destino)).h*60);
  if(b.blocos.reduce((n,x)=>n+x.dur,0)+at.dur>cap)return 'Sem tempo disponível nesse dia. Ajuste as horas primeiro.';
  const ids=new Set([...Object.values(S.agenda||{}),...Object.values(agenda)].flatMap(d=>d.blocos.map(x=>x.id)));
  let j=0,novo;do{novo=destino+'|'+at.top+'|manual'+j++;}while(ids.has(novo)||S.done?.[novo]);
  a.blocos=a.blocos.filter(x=>x.id!==id);b.blocos.push({...at,id:novo});return '';
}
export function ordenarAtividade(S,agenda,dia,id,direcao){
  const arr=agenda[dia]?.blocos;if(!arr)return false;
  const i=arr.findIndex(x=>x.id===id),j=i+direcao;
  if(i<0||j<0||j>=arr.length||S.done?.[id]||S.done?.[arr[j].id])return false;
  [arr[i],arr[j]]=[arr[j],arr[i]];return true;
}
