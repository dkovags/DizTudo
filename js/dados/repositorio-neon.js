// Repositório no Neon (portal): login Google pelo Neon Auth e dados no schema "diztudo",
// protegidos por RLS: só a conta autorizada (tabela diztudo.autorizados) lê e grava.
// Também cuida da tela de acesso e do registro de acessos do portal.

const DB = 'https://ep-little-poetry-b6g84hgd.c-2.sa-east-1.aws.neon.tech/neondb';
const AUTH_TOKEN = 'https://ep-little-poetry-b6g84hgd.neonauth.c-2.sa-east-1.aws.neon.tech/neondb/auth/token';
const PERMITIDO = 'kovags@gmail.com';

const $ = id => document.getElementById(id);

// Mostra a tela de acesso, faz o login e devolve { repo, dados, provas } ou null.
export async function entrarNeon() {
  const gmsg = $('gateMsg'), gbtn = $('entrar');
  const pedirLogin = txt => { gmsg.textContent = txt; gbtn.hidden = false; gbtn.disabled = false; };
  let mod;
  try { mod = await import('https://esm.sh/@neon/neon-js@0.10.2'); }
  catch (e) {
    try { mod = await import('https://esm.sh/@neondatabase/neon-js'); }
    catch (e2) { gmsg.textContent = 'Não foi possível carregar o login. Recarregue a página.'; return null; }
  }
  const client = mod.createClient(DB);
  const aqui = location.origin + location.pathname;
  gbtn.addEventListener('click', async () => {
    gbtn.disabled = true; gmsg.textContent = 'Abrindo o Google…';
    try { const r = await client.auth.signIn.social({ provider: 'google', callbackURL: aqui }); if (r && r.error) throw r.error; }
    catch (e) { pedirLogin('Não foi possível iniciar o login. Tente de novo.'); }
  });

  let sessao = null;
  try { const r = await client.auth.getSession(); sessao = r && r.data && r.data.session ? r.data : null; } catch (e) { /* sem sessão */ }
  if (!sessao) { pedirLogin('Acesso restrito. Entre com a sua conta Google.'); return null; }

  const email = String(sessao.user && sessao.user.email || '').toLowerCase();
  if (email !== PERMITIDO) {
    await client.auth.signOut().catch(() => {});
    pedirLogin(`A conta ${email} não tem acesso a este sistema.`);
    return null;
  }

  gmsg.textContent = 'Carregando seus dados…';
  const banco = typeof client.schema === 'function' ? client.schema('diztudo') : client;
  let r = await banco.from('estado').select('dados,provas').limit(1);
  if (!r.error && (!r.data || !r.data.length)) r = await banco.from('estado').insert({}).select('dados,provas');
  if (r.error || !r.data || !r.data.length) { gmsg.textContent = 'Sem acesso aos dados. Tente sair e entrar de novo.'; return null; }

  // Gravação com espera curta, agrupando alterações, e nova tentativa em caso de falha.
  const pend = {};
  let tm = null, salvando = Promise.resolve();
  const st = t => { $('salvo').textContent = t; };
  async function enviar() {
    const body = { ...pend };
    for (const k in pend) delete pend[k];
    if (!Object.keys(body).length) return;
    body.atualizado_em = new Date().toISOString();
    st('salvando…');
    const u = await banco.from('estado').update(JSON.parse(JSON.stringify(body))).not('user_id', 'is', null);
    if (u.error) {
      for (const k in body) if (k !== 'atualizado_em' && !(k in pend)) pend[k] = body[k];
      st('falha ao salvar, tentando de novo');
      clearTimeout(tm); tm = setTimeout(flush, 5000);
    } else st('salvo');
  }
  function flush() { clearTimeout(tm); return (salvando = salvando.then(enviar, enviar)); }

  const repo = {
    descricao: 'Seus dados ficam salvos na sua conta e aparecem em qualquer aparelho. O backup serve como cópia extra.',
    carregar: () => ({ dados: r.data[0].dados, provas: r.data[0].provas }),
    salvar(k, v) { pend[k] = v; st('alterado'); clearTimeout(tm); tm = setTimeout(flush, 1500); return true; },
    flush,
  };

  // Registro de acessos com o JWT do Neon Auth, para o servidor conferir o e-mail.
  (async () => {
    let t = (sessao.session && sessao.session.token) || '';
    if (t.split('.').length !== 3) {
      try { const resp = await fetch(AUTH_TOKEN, { credentials: 'include' }); const j = await resp.json(); t = (j && j.token) || ''; } catch (e) { t = ''; }
    }
    try { if (window.registrar) window.registrar('entrou no DizTudo', { usuario: email, token_neon: t }); } catch (e) { /* opcional */ }
  })();

  document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'hidden') flush(); });
  $('sair').addEventListener('click', async () => { try { await flush(); } catch (e) { /* segue */ } await client.auth.signOut(); location.replace(aqui); });
  $('contaEmail').textContent = email;
  $('conta').hidden = false;
  $('gate').hidden = true;
  const { dados, provas } = repo.carregar();
  return { repo, dados, provas };
}
