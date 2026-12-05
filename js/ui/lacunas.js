// Aba 5: lacunas, desempenho por tópico e backup.
import { $, esc, pct, cor, confirmar } from './util.js';
import { ERROS } from '../dominio/bancas.js';
import { avaliados, listarLacunas, erroMaisComum, LIMIAR_LACUNA } from '../dominio/proficiencia.js';

export function montar(ctx) {
  $('bkDesc').textContent = ctx.repo.descricao;
  $('lacList').addEventListener('click', e => {
    const b = e.target.closest('[data-ref]');
    if (b) ctx.reforcar(b.dataset.ref);
  });
  $('copiar').addEventListener('click', async () => {
    try { await navigator.clipboard.writeText(JSON.stringify(ctx.S)); $('bkMsg').textContent = 'Backup copiado.'; }
    catch (e) { $('bk').value = JSON.stringify(ctx.S); $('bkMsg').textContent = 'Copie o texto do campo abaixo.'; }
  });
  $('restaurar').addEventListener('click', () => {
    try {
      const x = JSON.parse($('bk').value);
      if (!x.disc) throw 0;
      ctx.S = x; ctx.salvar();
      ctx.repo.flush().then(() => location.reload());
    } catch (e) { $('bkMsg').textContent = 'Backup inválido.'; }
  });
  $('zerar').addEventListener('click', () => {
    const b = $('zerar');
    if (!confirmar(b, 'Confirmar: zerar?')) return;
    ctx.S.prof = {}; ctx.salvar();
    delete b.dataset.c; b.textContent = 'Zerar desempenho';
    $('bkMsg').textContent = 'Desempenho zerado.';
    ctx.render();
  });
}

export function render(ctx) {
  const S = ctx.S, tops = ctx.topicos(), av = avaliados(S, tops), lac = listarLacunas(S, tops);
  $('lacList').innerHTML = lac.length
    ? lac.map(t => {
      const er = erroMaisComum(S.prof[t.id]);
      return `<div class="blk" style="grid-template-columns:1fr auto"><span><span class="dot" style="background:${cor(t.i)}"></span><b>${esc(t.t.nome)}</b> <span class="small mute">${esc(t.d.nome)} · domínio ${pct(t.p)}${er ? ' · ' + ERROS[er] : ''}</span></span><button class="btn red" type="button" data-ref="${esc(t.id)}">Reforçar</button></div>`;
    }).join('')
    : `<p class="mute">${av.length ? 'Nenhuma lacuna detectada até agora.' : 'Responda questões para o sistema identificar lacunas.'}</p>`;
  $('desBody').innerHTML = av.length
    ? av.sort((a, b) => a.p - b.p).map(t => {
      const P = S.prof[t.id], er = erroMaisComum(P);
      return `<tr><td>${esc(t.t.nome)}</td><td class="n">${P.n}</td><td class="n">${P.ok}</td><td><div class="bar" title="${pct(t.p)}"><b style="width:${pct(t.p)};background:${t.p < LIMIAR_LACUNA ? 'var(--red)' : 'var(--green)'}"></b></div></td><td>${er ? ERROS[er] : '–'}</td></tr>`;
    }).join('')
    : '<tr><td colspan="5" class="mute">Sem respostas ainda.</td></tr>';
}
