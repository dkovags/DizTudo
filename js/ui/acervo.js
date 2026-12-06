// Aba 1, parte de cima: escolher um concurso do acervo de provas (só no portal, que tem a API).
// – Prova ainda não aplicada: o plano vai até a data da prova.
// – Concurso já realizado: o candidato define por quantos dias vai estudar mirando aquele concurso.
// Ao escolher, o edital do acervo (quando já tem texto) vai para o campo do texto do edital e a IA monta o conteúdo.
import { $, esc, linkSeguro } from './util.js';
import { BANCAS } from '../dominio/bancas.js';
import { isoParaBR, hoje } from '../dominio/datas.js';
import { escolherConcurso, mudarPrazo, textoFase, normalizarDias, DIAS_PADRAO } from '../dominio/alvo.js';
import { aplicarEstrutura } from './edital.js';

const NOMES_ACERVO = { ...Object.fromEntries(Object.entries(BANCAS).map(([k, b]) => [k, b.nome])) };

let pagina = 1;
let itens = [];

function modo() {
  return document.querySelector('input[name="acModo"]:checked').value;
}

function filtros() {
  return { situacao: modo(), banca: $('acBanca').value, orgao: $('acOrgao').value.trim(), cargo: $('acCargo').value.trim() };
}

function linha(c, i) {
  const banca = NOMES_ACERVO[c.banca] || c.banca;
  const info = [banca, c.ano, textoFase(c.fase)].filter(Boolean).join(' · ');
  const conta = modo() === 'realizados'
    ? `${c.provas} caderno${c.provas === 1 ? '' : 's'} de prova, ${c.gabaritos} gabarito${c.gabaritos === 1 ? '' : 's'}`
    : (c.edital ? 'edital disponível para leitura' : (c.editais ? 'edital publicado (texto ainda em processamento)' : 'sem edital no acervo ainda'));
  const cargos = (c.cargos || []).slice(0, 6).map(x => `<span class="k">${esc(x)}</span>`).join(' · ');
  const link = linkSeguro(c.editalUrl) ? ` · <a href="${esc(c.editalUrl)}" target="_blank" rel="noopener">edital oficial</a>` : '';
  return `<div class="blk" style="grid-template-columns:1fr auto"><span><b>${esc(c.nome)}</b><br><span class="k">${esc(info)} · ${esc(conta)}${link}</span>${cargos ? '<br><span class="small">Cargos: ' + cargos + '</span>' : ''}</span><button class="btn" type="button" data-ac="${i}">Escolher</button></div>`;
}

function rAlvo(ctx) {
  const a = ctx.S.alvo;
  $('acAlvo').hidden = !a;
  if (!a) return;
  const quando = ctx.S.prova
    ? (a.modo === 'realizados' ? `estudo até ${isoParaBR(ctx.S.prova)} (${a.dias} dias a partir da escolha)` : `prova em ${isoParaBR(ctx.S.prova)}`)
    : 'informe a data da prova abaixo';
  $('acAlvo').textContent = `Concurso-alvo: ${a.nome} (${NOMES_ACERVO[a.banca] || a.banca}) · ${quando}.`;
  $('provaRot').textContent = a.modo === 'realizados' ? 'Data-alvo (fim do prazo de estudo)' : 'Data da prova';
}

async function buscar(ctx, mais = false) {
  pagina = mais ? pagina + 1 : 1;
  const f = filtros();
  const q = new URLSearchParams({ ...f, pagina: String(pagina) });
  $('acBuscar').disabled = true; $('acMsg').textContent = 'Buscando…';
  try {
    const r = await ctx.api.chamar('GET', '/acervo/concursos?' + q.toString());
    itens = mais ? itens.concat(r.itens) : r.itens;
    $('acRes').innerHTML = itens.length ? itens.map(linha).join('') : '<p class="small mute">Nenhum concurso com esses filtros.</p>';
    $('acMais').hidden = !r.mais;
    $('acMsg').textContent = itens.length ? `${itens.length}${r.mais ? '+' : ''} concurso${itens.length === 1 ? '' : 's'}.` : '';
  } catch (e) {
    $('acMsg').textContent = e.message || 'Não consegui consultar o acervo.';
  }
  $('acBuscar').disabled = false;
}

async function escolher(ctx, c) {
  const S = ctx.S;
  const m = modo();
  const r = escolherConcurso(c, m, { hoje: hoje(), dias: $('acDias').value, cargoFiltro: $('acCargo').value, bancas: BANCAS });
  Object.assign(S, r);
  if (m === 'abertos') S.prova = '';   // vem do edital (extração) ou o candidato informa
  $('cargo').value = S.cargo; $('cargoAlvo').value = S.cargoAlvo; $('prova').value = S.prova;
  if (r.banca) $('banca').value = S.banca;
  if (c.editalUrl && linkSeguro(c.editalUrl)) { S.link = c.editalUrl; $('link').value = c.editalUrl; }
  ctx.replanejar(); ctx.render(); rAlvo(ctx);
  if (!c.edital) {
    $('acMsg').textContent = 'Concurso escolhido. O edital ainda não tem texto no acervo: envie o PDF ou cole o conteúdo abaixo.';
    return;
  }
  $('acMsg').textContent = 'Lendo o edital do acervo…';
  try {
    const cargo = S.cargoAlvo || '';
    const e = await ctx.api.chamar('GET', '/acervo/editais/' + encodeURIComponent(c.edital) + (cargo ? '?cargo=' + encodeURIComponent(cargo) : ''));
    $('bruto').value = e.texto;
    ctx.editalAcervo = { id: c.edital, cargo };
    // outro candidato já extraiu este edital para este cargo: usa a estrutura gravada, sem gastar IA
    if (e.estrutura && aplicarEstrutura(ctx, e.estrutura)) {
      $('acMsg').textContent = 'Edital carregado com o conteúdo programático já extraído para este cargo. Confira e clique em Aplicar edital.';
      $('bruto').scrollIntoView({ behavior: 'smooth', block: 'center' });
      return;
    }
    if (ctx.ia.disponivel) {
      $('acMsg').textContent = 'Edital carregado. Extraindo o conteúdo programático com IA…';
      $('extrair').click();
    } else {
      $('acMsg').textContent = 'Edital carregado no campo "Texto do edital". Sem IA disponível, monte o conteúdo programático a partir dele.';
    }
    $('bruto').scrollIntoView({ behavior: 'smooth', block: 'center' });
  } catch (err) {
    $('acMsg').textContent = err.message || 'Não consegui ler o edital do acervo.';
  }
}

export function montar(ctx) {
  if (!ctx.api) { $('acervoBox').hidden = true; $('acSemApi').hidden = false; return; }
  $('acBanca').innerHTML = '<option value="">Todas</option>' + Object.entries(NOMES_ACERVO).map(([k, n]) => `<option value="${k}">${esc(n)}</option>`).join('');
  const a = ctx.S.alvo;
  if (a) {
    const r = document.querySelector(`input[name="acModo"][value="${a.modo}"]`);
    if (r) r.checked = true;
    $('acDias').value = a.dias || DIAS_PADRAO;
  }
  const trocarModo = () => { $('acPrazoBox').hidden = modo() !== 'realizados'; $('acRes').innerHTML = ''; $('acMais').hidden = true; $('acMsg').textContent = ''; itens = []; };
  document.querySelectorAll('input[name="acModo"]').forEach(r => r.addEventListener('change', trocarModo));
  $('acPrazoBox').hidden = modo() !== 'realizados';
  $('acBuscar').addEventListener('click', () => buscar(ctx));
  ['acOrgao', 'acCargo'].forEach(id => $(id).addEventListener('keydown', e => { if (e.key === 'Enter') buscar(ctx); }));
  $('acMais').addEventListener('click', () => buscar(ctx, true));
  $('acRes').addEventListener('click', ev => {
    const b = ev.target.closest('[data-ac]');
    if (b) escolher(ctx, itens[+b.dataset.ac]);
  });
  // mudar o prazo depois de escolher um concurso já realizado refaz a data-alvo
  $('acDias').addEventListener('change', () => {
    $('acDias').value = normalizarDias($('acDias').value);
    const r = mudarPrazo(ctx.S.alvo, hoje(), $('acDias').value);
    if (!r) return;
    Object.assign(ctx.S, r);
    $('prova').value = ctx.S.prova;
    ctx.replanejar(); ctx.render(); rAlvo(ctx);
  });
  rAlvo(ctx);
}

export function render(ctx) { if (ctx.api) rAlvo(ctx); }
