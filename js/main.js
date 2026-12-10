// Ponto de entrada. Escolhe onde os dados ficam e de onde vem a IA, e liga a interface:
// – protótipo no Claude: navegador (localStorage) e IA da página;
// – portal: API PHP em kovags.com/api/diztudo (padrão do SplitApp), que guarda os dados e chama a IA;
// – portal antes da virada: versão anterior (Data API do Neon), sem IA.
import { iniciarApp } from './ui/app.js?v=15';
import { criarRepositorioLocal } from './dados/repositorio-local.js';
import { criarIA } from './servicos/ia.js?v=13';
import { apiEscolhida, criarClienteApi } from './dados/api.js';

const noClaude = !!(window.claude && typeof window.claude.use === 'function');
if (noClaude) {
  document.getElementById('gate').hidden = true;
  const repo = criarRepositorioLocal();
  const { dados, provas } = repo.carregar();
  const ctx = iniciarApp({ repo, modo: 'prototipo', dados, provas });
  window.claude.use('sample').then(s => { if (s) ctx.definirIA(criarIA(s)); }).catch(() => {});
} else {
  const base = apiEscolhida();
  if (base) {
    const api = criarClienteApi(base);
    const { entrarApi } = await import('./dados/repositorio-api.js');
    const r = await entrarApi(api);
    if (r) {
      const ctx = iniciarApp({ repo: r.repo, modo: 'portal', dados: r.dados, provas: r.provas, api, usuario: r.eu });
      if (r.eu.ia) {
        const { criarSampleApi } = await import('./servicos/ia-api.js');
        ctx.definirIA(criarIA(criarSampleApi(api)));
      }
    }
  } else {
    const { entrarNeon } = await import('./dados/repositorio-neon.js');
    const r = await entrarNeon();
    if (r) iniciarApp({ repo: r.repo, modo: 'portal', dados: r.dados, provas: r.provas });
  }
}
