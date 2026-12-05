// Linha das disciplinas (estilo mapa de metrô) com o domínio medido de cada uma.
import { $, esc, pct, cor } from './util.js';
import { dominioMedido } from '../dominio/proficiencia.js';

export function montar(ctx) {
  new ResizeObserver(() => desenhar(ctx)).observe($('metro'));
}

export function desenhar(ctx) {
  const svg = $('metro');
  const W = svg.clientWidth;
  if (!W) return;
  const disc = ctx.S.disc, n = disc.length;
  if (!n) { svg.innerHTML = ''; return; }
  const pad = Math.max(28, Math.min(60, W / (n * 2))), y = 52, step = n > 1 ? (W - 2 * pad) / (n - 1) : 0, estreito = W < 520;
  let s = '';
  disc.forEach((d, i) => {
    if (i < n - 1) s += `<line x1="${pad + i * step}" y1="${y}" x2="${pad + (i + 1) * step}" y2="${y}" stroke="${cor(i)}" stroke-width="12" stroke-linecap="round"/>`;
  });
  const tops = ctx.topicos();
  disc.forEach((d, i) => {
    const x = n > 1 ? pad + i * step : W / 2;
    const m = dominioMedido(ctx.S, tops, d);
    s += `<circle cx="${x}" cy="${y}" r="20" fill="var(--bg)" stroke="${cor(i)}" stroke-width="7"/>` + (m == null ? '' : `<circle cx="${x}" cy="${y}" r="${Math.max(2, 13 * m)}" fill="${cor(i)}"/>`);
    s += `<text x="${x}" y="${y + 46}" text-anchor="middle" font-family="Figtree" font-weight="800" font-size="15" fill="currentColor">${m == null ? '–' : pct(m)}</text>`;
    const nm = d.nome.replace(/^(Noções de |Direito |Língua )/, '');
    const alt = n > 6 && i % 2;
    const lim = Math.max(6, Math.min(22, Math.floor(step * (n > 6 ? 2 : 1) / (estreito ? 8 : 7.5))));
    s += `<text x="${x}" y="${y + 66 + (alt ? 17 : 0)}" text-anchor="middle" font-family="Figtree" font-size="${estreito ? 11 : 13}" fill="currentColor" opacity=".7">${esc(nm.length > lim ? nm.slice(0, lim - 1) + '…' : nm)}</text>`;
  });
  svg.innerHTML = s;
  svg.style.color = 'var(--ink)';
}
