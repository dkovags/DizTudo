// Aba 1: "O que a banca mais cobra" – questões das provas do acervo, classificadas por disciplina e assunto,
// num período escolhido (1, 2, 3, 5 ou 10 anos, ou todo o acervo). Só no portal (precisa da API).
import { $, esc, pct } from './util.js';
import { BANCAS } from '../dominio/bancas.js';
import { resumirIncidencia } from '../dominio/incidencia.js';

function barra(frac) {
  return `<span style="display:inline-block;height:8px;border-radius:4px;background:#6B3FA0;vertical-align:middle;width:${Math.max(2, Math.round(frac * 160))}px"></span>`;
}

async function ver(ctx) {
  const banca = $('incBanca').value, anos = $('incAnos').value, disc = $('incDisc').value;
  $('incVer').disabled = true; $('incMsg').textContent = 'Consultando…';
  try {
    const q = new URLSearchParams({ banca, anos, disciplina: disc });
    const r = await ctx.api.chamar('GET', '/acervo/incidencia?' + q.toString());
    if (disc && $('incNivel').value === 'pai') {
      r.linhas = r.linhas.map(l => {
        const pai = r.hierarquia?.[l.assunto]?.pai;
        return pai ? { ...l, assunto: pai, nomeAssunto: r.nomesAssuntos[pai] } : l;
      });
    }
    const v = resumirIncidencia(r, disc);
    // lista de disciplinas para o filtro, a partir da primeira consulta sem disciplina
    if (!disc && v.itens.length) {
      const atual = $('incDisc').value;
      $('incDisc').innerHTML = '<option value="">Todas (por disciplina)</option>' + v.itens.map(i => `<option value="${esc(i.codigo)}">${esc(i.nome)}${i.temAssuntos ? '' : ' (sem assuntos)'}</option>`).join('');
      $('incDisc').value = atual;
    }
    if (!r.piloto.includes(banca)) {
      $('incRes').innerHTML = `<p class="small mute">A classificação das questões começou pelas provas da ${esc(r.piloto.map(b => (BANCAS[b] || {}).nome || b).join(' e '))}. As demais bancas entram depois do piloto.</p>`;
    } else if (!v.questoes) {
      $('incRes').innerHTML = '<p class="small mute">Ainda não há questões classificadas nesse recorte. A classificação roda aos poucos; tente um período maior ou volte mais tarde.</p>';
    } else {
      const cab = `<p class="small">${v.questoes} questões de ${v.cadernos} cadernos (${v.concursos} concursos${v.anos ? ', ' + v.anos : ''}).${v.amostraPequena ? ' <b>Amostra pequena:</b> use com cautela.' : ''}</p>`;
      const linhas = v.itens.map(i => `<tr><td>${esc(i.nome)}${i.temAssuntos && !disc ? ` <button class="btn alt" type="button" data-inc="${esc(i.codigo)}" style="padding:2px 8px">assuntos</button>` : ''}</td><td>${i.n}</td><td>${pct(i.frac)} ${barra(i.frac / v.maior)}</td></tr>`).join('');
      $('incRes').innerHTML = cab + `<div class="scroll"><table><thead><tr><th>${disc ? 'Assunto' : 'Disciplina'}</th><th>Questões</th><th>Peso</th></tr></thead><tbody>${linhas}</tbody></table></div>`
        + (disc && !v.temAssuntos ? '<p class="small mute">Esta disciplina ainda não tem lista de assuntos: consulte a incidência por disciplina.</p>' : '');
    }
    $('incMsg').textContent = '';
  } catch (e) {
    $('incMsg').textContent = e.message || 'Não consegui consultar.';
  }
  $('incVer').disabled = false;
}

export function montar(ctx) {
  if (!ctx.api) { $('incBox').hidden = true; return; }
  $('incBanca').innerHTML = Object.entries(BANCAS).map(([k, b]) => `<option value="${k}">${esc(b.nome)}</option>`).join('');
  $('incBanca').value = ctx.S.banca || 'cebraspe';
  $('incBanca').addEventListener('change', () => { $('incDisc').value = ''; $('incRes').innerHTML = ''; });
  $('incVer').addEventListener('click', () => ver(ctx));
  $('incRes').addEventListener('click', ev => {
    const b = ev.target.closest('[data-inc]');
    if (!b) return;
    $('incDisc').value = b.dataset.inc;
    ver(ctx);
  });
}
