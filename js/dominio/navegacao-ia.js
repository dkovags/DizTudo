// Hierarquia real do catálogo + conteúdos do edital sem correspondência exata.
import { normalizarBusca } from '../ui/combo.js?v=10';
const chave=(...p)=>JSON.stringify(p);
const norm=normalizarBusca;
export function montarCatalogo(remoto,tops){
  const ds=remoto?.disciplinas||{}, rows=[];
  for(const c of remoto?.conteudos||[]){
    if(!ds[c.disciplina]||!c.nomeConteudo)continue;
    const d=ds[c.disciplina], matches=tops.filter(t=>norm(t.d.nome)===norm(d)&&norm(t.t.nome)===norm(c.nomeConteudo));
    rows.push({disc:c.disciplina,discNome:d,pai:c.assunto?chave(c.disciplina,c.assunto):'',paiNome:c.nomeAssunto||'',id:chave(c.disciplina,c.conteudo),nome:c.nomeConteudo,top:matches.length===1?matches[0]:null});
  }
  // Tópicos importados continuam disponíveis mesmo sem correspondência segura.
  for(const t of tops){
    if(rows.some(r=>r.top?.id===t.id))continue;
    const d=Object.keys(ds).find(k=>norm(ds[k])===norm(t.d.nome))||chave('edital',t.d.nome);
    rows.push({disc:d,discNome:ds[d]||t.d.nome,pai:'',paiNome:'',id:t.id,nome:t.t.nome,top:t});
  }
  return rows;
}
export function recorte(rows,disc='',pai='',conteudo=''){
  return rows.filter(r=>(!disc||r.disc===disc)&&(!pai||r.pai===pai)&&(!conteudo||r.id===conteudo));
}
export function opcoesNivel(rows,nivel,disc=''){
  const map=new Map();
  for(const r of rows){
    const v=nivel==='disc'?r.disc:nivel==='pai'?r.pai:r.id;
    if(!v)continue;
    const nome=nivel==='disc'?r.discNome:nivel==='pai'?r.paiNome:r.nome;
    map.set(v,nivel==='disc'||disc?nome:r.discNome+' — '+nome);
  }
  return [...map].sort((a,b)=>a[1].localeCompare(b[1],'pt-BR'));
}
export function planejarQuestoes(rows,n,random=Math.random){
  if(!rows.length)return [];
  // Diversifica por disciplina antes de repetir um conteúdo.
  const grupos=new Map();
  for(const r of rows){if(!grupos.has(r.disc))grupos.set(r.disc,[]);grupos.get(r.disc).push(r);}
  const embaralhar=a=>{for(let i=a.length-1;i>0;i--){const j=Math.floor(random()*(i+1));[a[i],a[j]]=[a[j],a[i]];}return a;};
  const gs=embaralhar([...grupos.values()].map(g=>embaralhar([...g])));
  const out=[];let rodada=0;
  while(out.length<n){
    for(const g of gs){if(out.length===n)break;out.push(g[rodada%g.length]);}
    rodada++;
  }
  return out;
}
