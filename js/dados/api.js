// Cliente da API do DizTudo (kovags.com/api/diztudo), no padrão do SplitApp: o navegador fala só com a API,
// que guarda a sessão num cookie HttpOnly e é a única que acessa o banco e a IA.

export const API_PADRAO = 'https://kovags.com/api/diztudo';

// Virada da versão anterior (Data API do Neon) para a API. Antes da virada, teste com ?api=1 no endereço.
export const API_LIGADA = false;

// Qual API usar, ou null para a versão anterior. Em localhost, ?api=<endereço> aponta para uma API de teste.
export function apiEscolhida(loc = location) {
  const q = new URLSearchParams(loc.search);
  const local = ['localhost', '127.0.0.1'].includes(loc.hostname);
  const pedida = q.get('api');
  if (local && pedida && /^https?:\/\//.test(pedida)) return pedida.replace(/\/$/, '');
  if (pedida === '0') return null;
  if (loc.hostname === 'diztudo.kovags.com') return API_PADRAO;   // endereço próprio: sempre pela API
  return API_LIGADA || pedida === '1' ? API_PADRAO : null;
}

export class ErroApi extends Error {
  constructor(status, corpo) {
    super((corpo && corpo.erro) || `A API respondeu ${status}.`);
    this.status = status;
    this.code = corpo && corpo.codigo;
  }
}

export function criarClienteApi(base) {
  async function chamar(metodo, caminho, corpo, {signal} = {}) {
    const op = { method: metodo, credentials: 'include', headers: { 'X-DizTudo': '1' } };
    if (signal) op.signal = signal;
    if (corpo !== undefined) { op.headers['Content-Type'] = 'application/json'; op.body = JSON.stringify(corpo); }
    let r;
    try { r = await fetch(base + caminho, op); }
    catch (e) { if (signal?.aborted) throw new ErroApi(0, { erro: 'Tempo limite de consulta excedido.', codigo: 'timeout' }); throw new ErroApi(0, { erro: 'Sem conexão com o servidor.', codigo: 'rede' }); }
    if (r.status === 204) return null;
    let j = null;
    try { j = await r.json(); } catch (e) { /* corpo vazio ou não JSON */ }
    if (signal?.aborted) throw new ErroApi(0, { erro: 'Tempo limite de consulta excedido.', codigo: 'timeout' });
    if (!r.ok) throw new ErroApi(r.status, j);
    return j;
  }
  return {
    base,
    chamar,
    urlLogin: volta => base + '/auth/google?volta=' + encodeURIComponent(volta),
  };
}
