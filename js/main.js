// Ponto de entrada. Uma só base de código para as duas versões:
//  - protótipo no Claude: dados no navegador e IA do Claude (capacidade "sample");
//  - portal (pessoal.kovags.com/diztudo): login Google e dados no Neon, sem IA por enquanto.
import { iniciarApp } from './ui/app.js';
import { criarRepositorioLocal } from './dados/repositorio-local.js';
import { criarIA } from './servicos/ia.js';

const noClaude = !!(window.claude && typeof window.claude.use === 'function');

if (noClaude) {
  document.getElementById('gate').hidden = true;
  const repo = criarRepositorioLocal();
  const { dados, provas } = repo.carregar();
  const ctx = iniciarApp({ repo, modo: 'prototipo', dados, provas });
  window.claude.use('sample').then(s => { if (s) ctx.definirIA(criarIA(s)); }).catch(() => {});
} else {
  const { entrarNeon } = await import('./dados/repositorio-neon.js');
  const r = await entrarNeon();
  if (r) iniciarApp({ repo: r.repo, modo: 'portal', dados: r.dados, provas: r.provas });
}
