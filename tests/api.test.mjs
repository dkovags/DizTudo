// Cliente da API no navegador: escolha da API (virada), erros e IA pela API.
import test from 'node:test';
import assert from 'node:assert/strict';
import { apiEscolhida, criarClienteApi, API_PADRAO, API_LIGADA } from '../js/dados/api.js';
import { criarSampleApi } from '../js/servicos/ia-api.js';
import { criarIA } from '../js/servicos/ia.js';

const loc = (u) => new URL(u);

test('virada: sem ?api usa a versão anterior até API_LIGADA; ?api=1 testa a API', () => {
  assert.equal(apiEscolhida(loc('https://pessoal.kovags.com/diztudo/')), API_LIGADA ? API_PADRAO : null);
  assert.equal(apiEscolhida(loc('https://pessoal.kovags.com/diztudo/?api=1')), API_PADRAO);
  assert.equal(apiEscolhida(loc('https://pessoal.kovags.com/diztudo/?api=0')), null);
});

test('diztudo.kovags.com sempre usa a API', () => {
  assert.equal(apiEscolhida(loc('https://diztudo.kovags.com/')), API_PADRAO);
});

test('endereço de API arbitrário só em localhost', () => {
  assert.equal(apiEscolhida(loc('http://127.0.0.1:8765/diztudo/?api=http://127.0.0.1:8099/api/diztudo/')), 'http://127.0.0.1:8099/api/diztudo');
  assert.notEqual(apiEscolhida(loc('https://pessoal.kovags.com/diztudo/?api=https://malicioso.example')), 'https://malicioso.example');
});

function falsoFetch(respostas) {
  const pedidos = [];
  globalThis.fetch = async (url, op) => {
    pedidos.push({ url, op, corpo: op.body ? JSON.parse(op.body) : undefined });
    const [status, corpo] = respostas.shift();
    return { status, ok: status >= 200 && status < 300, json: async () => corpo };
  };
  return pedidos;
}

test('cliente manda cookie e X-DizTudo, e converte erro da API', async () => {
  const pedidos = falsoFetch([[200, { email: 'a@b.c' }], [422, { erro: 'Horas inválidas.', codigo: 'validacao' }]]);
  const api = criarClienteApi('https://x/api');
  assert.deepEqual(await api.chamar('GET', '/eu'), { email: 'a@b.c' });
  assert.equal(pedidos[0].op.credentials, 'include');
  assert.equal(pedidos[0].op.headers['X-DizTudo'], '1');
  await assert.rejects(api.chamar('PUT', '/estado/dados', {}), e => e.status === 422 && e.message === 'Horas inválidas.' && e.code === 'validacao');
  assert.equal(api.urlLogin('https://p/diztudo/?api=1'), 'https://x/api/auth/google?volta=https%3A%2F%2Fp%2Fdiztudo%2F%3Fapi%3D1');
});

test('IA pela API usa os mesmos pedidos do protótipo', async () => {
  const pedidos = falsoFetch([[200, { valor: { questoes: [{ enunciado: 'Item', gabarito: 'c', alternativas: [] }] }, restantes: 9 }]]);
  const ia = criarIA(criarSampleApi(criarClienteApi('https://x/api')));
  assert.equal(ia.disponivel, true);
  const qs = await ia.gerarQuestoes({ banca: { nome: 'Cebraspe', estilo: 'C/E', tipo: 'CE' }, cargo: 'Analista', topico: { p: 0.3, id: 't1', d: { nome: 'D' }, t: { nome: 'T' } }, n: 1 });
  assert.equal(pedidos[0].url, 'https://x/api/ia');
  assert.equal(pedidos[0].corpo.json, true);
  assert.match(pedidos[0].corpo.prompt, /Cebraspe/);
  assert.equal(qs.length, 1);
  assert.equal(qs[0].gabarito, 'C');
});

test('painel pode cancelar uma consulta que excede o limite', async () => {
  const ctrl=new AbortController();
  globalThis.fetch=async (url, op)=>{
    assert.equal(op.signal,ctrl.signal);
    ctrl.abort();
    throw new Error('abort');
  };
  await assert.rejects(criarClienteApi('https://x/api').chamar('GET','/taxonomia/painel',undefined,{signal:ctrl.signal}),e=>e.code==='timeout');
});
