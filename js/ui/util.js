// Utilitários da interface.

export const $ = id => document.getElementById(id);

// Escapa texto antes de entrar em HTML.
export const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

export const pct = x => Math.round(x * 100) + '%';
export const num = x => String(x).replace('.', ',');
export const linkSeguro = u => /^https:\/\/\S+$/i.test(u || '');
export const novoId = () => Math.random().toString(36).slice(2, 10);

export const CORES = ['#6B3FA0', '#F2A12E', '#2E86AB', '#E4572E', '#3BA55C', '#C2185B', '#8E6CC8', '#0097A7'];
export const cor = i => CORES[i % CORES.length];
export const DIAS = ['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb'];

// Botão que pede um segundo clique para confirmar. Devolve true no segundo clique.
export function confirmar(btn, texto = 'Confirmar') {
  if (btn.dataset.c) return true;
  btn.dataset.c = 1;
  btn.textContent = texto;
  return false;
}
