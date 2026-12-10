import test from 'node:test';
import assert from 'node:assert/strict';
import { montarCatalogo, recorte, opcoesNivel, planejarQuestoes } from '../js/dominio/navegacao-ia.js';
import { criarIA } from '../js/servicos/ia.js';
const t={id:'Direito Constitucional::Direitos dos trabalhadores',d:{nome:'Direito Constitucional'},t:{nome:'Direitos dos trabalhadores'},p:.3};
const remoto={disciplinas:{con:'Direito Constitucional',adm:'Direito Administrativo'},conteudos:[{disciplina:'con',assunto:'soc',nomeAssunto:'Direitos sociais',conteudo:'trab',nomeConteudo:'Direitos dos trabalhadores'},{disciplina:'con',assunto:'soc',nomeAssunto:'Direitos sociais',conteudo:'saude',nomeConteudo:'Saúde'},{disciplina:'adm',assunto:'lic',nomeAssunto:'Licitações',conteudo:'dir',nomeConteudo:'Contratação direta'}]};
const rows=montarCatalogo(remoto,[t]);
test('três níveis e Todos, com vínculo apenas exato',()=>{
 assert.equal(rows.length,3);assert.equal(recorte(rows).length,3);
 assert.equal(recorte(rows,'con').length,2);assert.equal(opcoesNivel(rows,'pai').length,2);
 assert.equal(recorte(rows,'',rows[0].pai).length,2);assert.equal(recorte(rows,'adm',rows[0].pai).length,0);
 assert.equal(recorte(rows,'con',rows[0].pai,rows[0].id).length,1);
 assert.equal(rows[0].top.id,t.id);assert.equal(rows[1].top,null);
 assert.equal(montarCatalogo(null,[t])[0].top.id,t.id);
 assert.equal(new Set(planejarQuestoes(rows,2,()=>.5).map(r=>r.disc)).size,2);
});
test('IA: uma chamada, associação por slot e descarte de ids inválidos',async()=>{
 let calls=0;const sample={json:async p=>{calls++;assert.match(p,/Direitos dos trabalhadores/);return {questoes:[{id:2,enunciado:'B',gabarito:'E',alternativas:[]},{id:1,enunciado:'A',gabarito:'C',alternativas:[]},{id:9,enunciado:'X',gabarito:'C'},{id:1,enunciado:'duplicada',gabarito:'C'}]};}};
 const q=await criarIA(sample).gerarQuestoes({banca:{nome:'Teste',tipo:'CE'},cargo:'',roteiro:rows.slice(0,2),n:2});
 assert.equal(calls,1);assert.equal(q.length,2);assert.equal(q[0].top,null);assert.equal(q[1].top,t.id);
});
