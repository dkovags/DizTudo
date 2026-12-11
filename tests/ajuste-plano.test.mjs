import test from 'node:test';import assert from 'node:assert/strict';
import {copiarAgenda,moverAtividade,ordenarAtividade} from '../js/dominio/ajuste-plano.js';
import {TIPOS} from '../js/dominio/plano.js';
const h=new Date(2026,11,10),a='2026-12-10',b='2026-12-11';
const make=()=>({horas:Array(7).fill(2),horasDia:{},done:{x:1},agenda:{[a]:{blocos:[{id:'x',top:'a',dur:30,tipo:TIPOS.teoria},{id:'y',top:'b',dur:30,tipo:TIPOS.teoria},{id:'z',top:'c',dur:30,tipo:TIPOS.teoria,de:'2026-12-05',origem:'old'}]},[b]:{blocos:[]}},fila:[{id:'q'}]});
test('rascunho, ordem, mudança de dia e preservação de histórico',()=>{const S=make(),d=copiarAgenda(S,h);assert.equal(ordenarAtividade(S,d,a,'y',-1),false);assert.equal(ordenarAtividade(S,d,a,'z',-1),true);assert.equal(moverAtividade(S,d,a,'x',b).length>0,true);assert.equal(moverAtividade(S,d,a,'z',b),'');assert.equal(d[b].blocos[0].origem,'old');assert.equal(d[b].blocos[0].de,'2026-12-05');assert.equal(S.agenda[a].blocos.length,3);assert.deepEqual(S.fila,[{id:'q'}]);assert.equal(S.done.x,1);});
test('sem capacidade e véspera protegida',()=>{const S=make(),d=copiarAgenda(S,h);S.horasDia[b]=0;assert.match(moverAtividade(S,d,a,'y',b),/Sem tempo/);S.horasDia[b]=2;S.prova='2026-12-12';assert.match(moverAtividade(S,d,a,'y',b),/véspera/);assert.equal(d[a].blocos.length,3);});
