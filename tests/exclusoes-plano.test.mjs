import test from 'node:test';
import assert from 'node:assert/strict';
import { estadoPadrao, normalizarEstado } from '../js/dados/estado.js';
import { parseEdital } from '../js/dominio/edital.js';
import { listarTopicos } from '../js/dominio/prioridade.js';
import { gerarPlano, congelar, listarAtrasados, liberarFuturo, TIPOS } from '../js/dominio/plano.js';
import { retirarConteudo, reincluirConteudo, retirarAtividade, excluidosPlano } from '../js/dominio/exclusoes-plano.js';
const h=new Date(2026,11,10), dia='2026-12-10', ant='2026-12-09';
function fixture(){
 const S=estadoPadrao(); S.cargo='Concurso A';S.prova='2026-12-20';S.horas=Array(7).fill(2);S.disc=parseEdital('Português | 10: A; B');
 const tops=listarTopicos(S,null),[a,b]=tops.map(t=>t.id);
 S.done={feito:1};S.estudos={[a]:[ant]};S.prof={[a]:{p:.8,n:10,ok:8}};
 S.agenda={[dia]:{blocos:[{id:'feito',top:a,tipo:TIPOS.teoria,dur:30},{id:'pend',top:a,tipo:TIPOS.revisao,dur:30},{id:'outro',top:b,tipo:TIPOS.teoria,dur:30}]},[ant]:{blocos:[{id:'atraso',top:a,tipo:TIPOS.teoria,dur:30}]}};
 S.fila=[{id:'fila',top:a,tipo:TIPOS.teoria,dur:30,de:ant}];return {S,tops,a,b};
}
test('retirar conteúdo preserva edital, histórico, outros blocos e exclui atrasos/revisões/futuro',()=>{
 const {S,tops,a,b}=fixture();const antes=JSON.stringify([S.disc,S.prof,S.done,S.estudos]);
 assert.equal(retirarConteudo(S,a,h),true);assert.equal(retirarConteudo(S,a,h),false);assert.equal(S.fila.length,0);assert.equal(listarAtrasados(S,tops,h).length,0);
 let p=gerarPlano(S,tops,h,{atrasados:S.fila});assert.equal(p.dias[0].blocos.reduce((n,x)=>n+x.dur,0),120);assert.ok(p.dias[0].blocos.some(x=>x.id==='outro'));
 assert.ok(p.dias.flatMap(d=>d.blocos).every(x=>x.t.id!==a||x.id==='feito'));congelar(S,p,h);
 assert.equal(JSON.stringify([S.disc,S.prof,S.done,S.estudos]),antes);
 const rec=normalizarEstado(JSON.parse(JSON.stringify(S))).S;assert.ok(excluidosPlano(rec).has(a));liberarFuturo(rec,h);
 p=gerarPlano(rec,tops,h,{atrasados:rec.fila});assert.ok(p.dias.flatMap(d=>d.blocos).every(x=>x.t.id!==a||x.id==='feito'));
 assert.equal(reincluirConteudo(rec,a),true);liberarFuturo(rec,h);p=gerarPlano(rec,tops,h,{atrasados:rec.fila});assert.ok(p.dias.flatMap(d=>d.blocos).some(x=>x.t.id===a&&x.id!=='feito'));assert.equal(listarAtrasados(rec,tops,h).length,0);
});
test('retirada por concurso, todos retirados e remoção de bloco isolado',()=>{
 const {S,tops,a,b}=fixture();assert.equal(retirarAtividade(S,dia,'feito',h),false);assert.equal(retirarAtividade(S,dia,'pend',h),true);assert.ok(!excluidosPlano(S).has(a));
 assert.ok(!gerarPlano(S,tops,h).dias[0].blocos.some(x=>x.id==='pend'));
 retirarConteudo(S,a,h);retirarConteudo(S,b,h);let p=gerarPlano(S,tops,h,{atrasados:S.fila});assert.deepEqual(p.dias.flatMap(d=>d.blocos).map(x=>x.id),['feito']);
 S.cargo='Concurso B';assert.equal(excluidosPlano(S).size,0);S.cargo='Concurso A';assert.equal(excluidosPlano(S).size,2);
});
