// Aba 5: lacunas, desempenho por tópico e backup.
import { $, esc, pct, cor, confirmar } from './util.js';
import { ERROS } from '../dominio/bancas.js';
import { avaliados, listarLacunas, erroMaisComum, LIMIAR_LACUNA } from '../dominio/proficiencia.js';

export function montar(ctx) {
  $('bkDesc').textContent = ctx.repo.descricao;
  $('lacList').addEventListener('click', e => {
    const b = e.target.closest('[data-lac-disc]');
    if (b) ctx.abrirDisciplina(Number(b.dataset.lacDisc), 'lacunas');
  });
  $('copiar').addEventListener('click', async () => {
    try { await navigator.clipboard.writeText(JSON.stringify(ctx.S)); $('bkMsg').textContent = 'Backup copiado.'; }
    catch (e) { $('dtRestore').open = true; $('bk').value = JSON.stringify(ctx.S); $('bk').select(); $('bkMsg').textContent = 'Copie o texto selecionado.'; }
  });
  $('restaurar').addEventListener('click', () => {
    try {
      const x = JSON.parse($('bk').value);
      if (!x || !Array.isArray(x.disc) || !x.prof || !Array.isArray(x.horas) || !x.done) throw 0;
      if (!confirmar($('restaurar'), 'Confirmar restauração')) return;
      ctx.S = x; ctx.salvar();
      ctx.repo.flush().then(() => location.reload());
    } catch (e) { $('bkMsg').textContent = 'Backup inválido.'; }
  });
  $('bk').addEventListener('input', () => { delete $('restaurar').dataset.c; $('restaurar').textContent = 'Restaurar backup'; });
  $('dtRestore').addEventListener('toggle', () => { if (!$('dtRestore').open) { delete $('restaurar').dataset.c; $('restaurar').textContent = 'Restaurar backup'; } });
  $('dtReset').addEventListener('toggle', () => { if (!$('dtReset').open) { delete $('zerar').dataset.c; $('zerar').textContent = 'Zerar desempenho'; } });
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
  const S=ctx.S,tops=ctx.topicos(),lac=listarLacunas(S,tops);
  const grupos=S.disc.map((d,i)=>({d,i,lac:lac.filter(t=>t.d===d)})).filter(g=>g.lac.length).sort((a,b)=>a.lac[0].p-b.lac[0].p);
  $('lacList').innerHTML=grupos.length?grupos.map(g=>'<button type="button" class="dt-disc-row" data-lac-disc="'+g.i+'"><span><span class="dot" style="background:'+cor(g.i)+'"></span><b>'+esc(g.d.nome)+'</b><small>'+g.lac.length+(g.lac.length===1?' lacuna':' lacunas')+'</small></span><span aria-hidden="true">›</span></button>').join(''):'<div class="dt-empty"><p>'+(!tops.length?'Selecione um edital para começar.':tops.some(t=>S.prof[t.id]?.n>0)?'Nenhuma lacuna identificada.':'Responda questões para identificar seus pontos de revisão.')+'</p><button class="btn alt" type="button" data-go="'+(tops.length?'questoes':'edital')+'">'+(tops.length?'Resolver questões':'Selecionar concurso')+'</button></div>';
}
