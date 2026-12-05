// Repositório pela API PHP (portal): login Google feito pela API, sessão em cookie HttpOnly,
// estado gravado com validação no servidor. Também cuida da tela de acesso e do registro de acessos do portal.
// Mesma interface dos outros repositórios: carregar() -> {dados, provas}; salvar(chave, valor); flush().

const $ = id => document.getElementById(id);

const ERROS_LOGIN = {
  'login-cancelado': 'O login foi cancelado.',
  'login-expirado': 'O login demorou demais. Tente de novo.',
  'login-falhou': 'O Google não confirmou o login. Tente de novo.',
};

function mensagemLogin(codigo) {
  if (!codigo) return '';
  if (codigo.startsWith('nao-autorizado:')) return `A conta ${codigo.slice(15)} não tem acesso a este sistema.`;
  return ERROS_LOGIN[codigo] || 'Não foi possível entrar. Tente de novo.';
}

// Mostra a tela de acesso, faz o login e devolve { repo, dados, provas, eu, api } ou null (indo para o Google).
export async function entrarApi(api) {
  const gmsg = $('gateMsg'), gbtn = $('entrar');
  const url = new URL(location.href);
  const erroLogin = url.searchParams.get('login_erro');
  if (erroLogin) { url.searchParams.delete('login_erro'); history.replaceState(null, '', url); }
  const pedirLogin = txt => { gmsg.textContent = txt; gbtn.hidden = false; gbtn.disabled = false; };
  gbtn.addEventListener('click', () => {
    gbtn.disabled = true; gmsg.textContent = 'Abrindo o Google…';
    location.assign(api.urlLogin(location.href));
  });

  let eu;
  try { eu = await api.chamar('GET', '/eu'); }
  catch (e) {
    if (e.status === 401) pedirLogin(mensagemLogin(erroLogin) || 'Acesso restrito. Entre com a sua conta Google.');
    else gmsg.textContent = 'O servidor não respondeu. Recarregue a página em instantes.';
    return null;
  }

  gmsg.textContent = 'Carregando seus dados…';
  let estado;
  try { estado = await api.chamar('GET', '/estado'); }
  catch (e) { gmsg.textContent = 'Não foi possível carregar seus dados: ' + e.message; return null; }

  // Gravação com espera curta, agrupando alterações. Falha de rede tenta de novo; dado recusado pelo servidor não.
  const pend = {};
  let tm = null, salvando = Promise.resolve();
  const st = t => { $('salvo').textContent = t; };
  async function enviar() {
    const chaves = Object.keys(pend);
    if (!chaves.length) return;
    st('salvando…');
    for (const k of chaves) {
      const v = pend[k];
      delete pend[k];
      try { await api.chamar('PUT', '/estado/' + k, v); }
      catch (e) {
        if (e.status === 422) { st('não salvo: ' + e.message); continue; }
        if (e.status === 401) { if (!(k in pend)) pend[k] = v; st('sessão encerrada, recarregue a página para entrar de novo'); return; }
        if (!(k in pend)) pend[k] = v;
        st('falha ao salvar, tentando de novo');
        clearTimeout(tm); tm = setTimeout(flush, 5000);
        return;
      }
    }
    if (!Object.keys(pend).length) st('salvo');
  }
  function flush() { clearTimeout(tm); return (salvando = salvando.then(enviar, enviar)); }

  const repo = {
    descricao: 'Seus dados ficam salvos na sua conta e aparecem em qualquer aparelho. O backup serve como cópia extra.',
    carregar: () => ({ dados: estado.dados, provas: estado.provas }),
    salvar(k, v) { pend[k] = v; st('alterado'); clearTimeout(tm); tm = setTimeout(flush, 1500); return true; },
    flush,
  };

  // Registro de acessos do portal com o ID token do Google do login (a API entrega uma única vez).
  (async () => {
    try {
      const r = await api.chamar('GET', '/auth/registro');
      if (r && r.token && window.registrar) window.registrar('entrou no DizTudo', { usuario: eu.email, token_google: r.token });
    } catch (e) { /* opcional */ }
  })();

  document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'hidden') flush(); });
  $('sair').addEventListener('click', async () => {
    try { await flush(); } catch (e) { /* segue */ }
    try { await api.chamar('POST', '/auth/sair'); } catch (e) { /* segue */ }
    location.replace(location.origin + location.pathname + location.search);
  });
  $('contaEmail').textContent = eu.email;
  $('conta').hidden = false;
  $('gate').hidden = true;
  return { repo, dados: estado.dados, provas: estado.provas, eu };
}
