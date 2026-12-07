// Recortes do acervo: incidência por órgão e por cargo e o que os editais estruturados pedem (views de resumo).
// Só no portal (precisa da API).
import { $, esc, pct } from './util.js';
import { BANCAS } from '../dominio/bancas.js';
import { listaRecorte, incidenciaRecorte, pedidosEditais } from '../dominio/resumos.js';

const estado = { tipo: 'orgaos', escolhido: null, nomeEscolhido: '', disciplina: '' };

function barra(frac) {
  return `<span style="display:inline-block;height:8px;border-radius:4px;background:#2E86AB;vertical-align:middle;width:${Math.max(2, Math.round(frac * 160))}px"></span>`;
}

function tabela(cab, linhas) {
  return `<div class="scroll"><table><thead><tr>${cab.map(c => `<th>${c}</th>`).join('')}</tr></thead><tbody>${linhas.join('')}</tbody></table></div>`;
}

function voltar(texto) {
  return `<button class="btn alt" type="button" data-res-voltar style="padding:2px 8px">${esc(texto)}</button> `;
}

async function ver(ctx) {
  const banca = $('resBanca').value, busca = $('resBusca').value.trim();
  const q = new URLSearchParams();
  if (banca) q.set('banca', banca);
  if (estado.tipo === 'orgaos' && estado.escolhido) q.set('orgao', estado.escolhido);
  if (estado.tipo === 'cargos' && estado.escolhido) q.set('cargo', estado.escolhido);
  if (estado.disciplina) q.set('disciplina', estado.disciplina);
  if (!estado.escolhido && busca && estado.tipo !== 'editais') q.set('busca', busca);
  $('resVer').disabled = true; $('resMsg').textContent = 'Consultando…';
  try {
    const r = await ctx.api.chamar('GET', `/acervo/resumo/${estado.tipo}?` + q.toString());
    $('resRes').innerHTML = desenhar(r);
    $('resMsg').textContent = '';
  } catch (e) {
    $('resMsg').textContent = e.message || 'Não consegui consultar.';
  }
  $('resVer').disabled = false;
}

function desenhar(r) {
  if (estado.tipo === 'editais') {
    const v = pedidosEditais(r);
    if (!v.itens.length) return '<p class="small mute">Ainda não há editais estruturados nesse recorte. A estrutura é extraída aos poucos, os concursos mais recentes primeiro.</p>';
    const cab = `<p class="small">${estado.disciplina ? voltar('← todas as disciplinas') : ''}${v.editais} editais estruturados, ${v.concursos} concursos, ${v.cargos} cargos.</p>`;
    if (estado.disciplina) {
      return cab + tabela(['Assunto', 'Cargos que pedem', 'Editais', 'Tópicos'],
        v.itens.map(i => `<tr><td>${esc(i.nome)}</td><td>${i.cargos} ${barra(i.frac)}</td><td>${i.editais}</td><td>${i.topicos}</td></tr>`));
    }
    return cab + tabela(['Disciplina', 'Bloco', 'Cargos que pedem', 'Editais', 'Questões (média)'],
      v.itens.map(i => `<tr><td>${esc(i.nome)}${i.temDisciplina ? ` <button class="btn alt" type="button" data-res-disc="${esc(i.codigo)}" style="padding:2px 8px">assuntos</button>` : ''}</td>`
        + `<td>${esc(i.bloco)}</td><td>${i.cargos} ${barra(i.frac)}</td><td>${i.editais}</td><td>${i.questoesMedia != null ? String(i.questoesMedia).replace('.', ',') : '–'}</td></tr>`));
  }
  if (!estado.escolhido) {
    const lista = listaRecorte(r, estado.tipo);
    if (!lista.length) return '<p class="small mute">Nenhum ' + (estado.tipo === 'orgaos' ? 'órgão' : 'cargo') + ' com questões classificadas nesse recorte. A classificação das provas ainda está começando.</p>';
    return tabela([estado.tipo === 'orgaos' ? 'Órgão' : 'Cargo', 'Questões', 'Concursos', 'Período'],
      lista.map(l => `<tr><td><a href="#" data-res-escolher="${esc(l.chave)}" data-res-nome="${esc(l.nome)}">${esc(l.nome)}</a></td><td>${l.questoes}</td><td>${l.concursos}</td><td>${esc(l.periodo)}</td></tr>`));
  }
  const v = incidenciaRecorte(r, estado.disciplina);
  const titulo = `<p class="small">${voltar(estado.disciplina ? '← disciplinas' : '← lista')}<b>${esc(estado.nomeEscolhido)}</b>: ${v.total} questões`
    + `${v.concursos ? ` em ${v.concursos}+ concursos` : ''}${v.periodo ? ` (${v.periodo})` : ''}.</p>`;
  if (!v.itens.length) return titulo + '<p class="small mute">Sem questões classificadas nesse recorte.</p>';
  return titulo + tabela([estado.disciplina ? 'Assunto' : 'Disciplina', 'Questões', 'Peso'],
    v.itens.map(i => `<tr><td>${esc(i.nome)}${!estado.disciplina && i.codigo ? ` <button class="btn alt" type="button" data-res-disc="${esc(i.codigo)}" style="padding:2px 8px">assuntos</button>` : ''}</td><td>${i.n}</td><td>${pct(i.frac)} ${barra(i.frac / v.maior)}</td></tr>`));
}

export function montar(ctx) {
  if (!ctx.api) { $('resBox').hidden = true; return; }
  $('resBanca').innerHTML = '<option value="">Todas as bancas</option>' + Object.entries(BANCAS).map(([k, b]) => `<option value="${k}">${esc(b.nome)}</option>`).join('');
  const reiniciar = () => { estado.escolhido = null; estado.nomeEscolhido = ''; estado.disciplina = ''; $('resRes').innerHTML = ''; };
  $('resTipo').addEventListener('change', () => {
    estado.tipo = $('resTipo').value;
    $('resBuscaCx').hidden = estado.tipo === 'editais';
    reiniciar();
  });
  $('resBanca').addEventListener('change', () => { estado.disciplina = ''; $('resRes').innerHTML = ''; });
  $('resVer').addEventListener('click', () => { reiniciar(); ver(ctx); });
  $('resBusca').addEventListener('keydown', ev => { if (ev.key === 'Enter') { ev.preventDefault(); reiniciar(); ver(ctx); } });
  $('resRes').addEventListener('click', ev => {
    const esc_ = ev.target.closest('[data-res-escolher]');
    const disc = ev.target.closest('[data-res-disc]');
    const volta = ev.target.closest('[data-res-voltar]');
    if (esc_) { ev.preventDefault(); estado.escolhido = esc_.dataset.resEscolher; estado.nomeEscolhido = esc_.dataset.resNome; estado.disciplina = ''; }
    else if (disc) estado.disciplina = disc.dataset.resDisc;
    else if (volta) { if (estado.disciplina) estado.disciplina = ''; else { estado.escolhido = null; estado.nomeEscolhido = ''; } }
    else return;
    ver(ctx);
  });
}
