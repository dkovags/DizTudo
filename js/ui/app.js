// Aplicação: junta estado, repositório, IA e as telas.
import { $ } from './util.js';
import { normalizarEstado } from '../dados/estado.js';
import { listarTopicos } from '../dominio/prioridade.js';
import { incidencia } from '../dominio/provas.js';
import { BANCAS } from '../dominio/bancas.js';
import { isoParaBR, hoje } from '../dominio/datas.js';
import { liberarFuturo } from '../dominio/plano.js';
import * as linha from './linha.js?v=5';
import * as edital from './edital.js';
import * as perfil from './perfil.js';
import * as plano from './plano.js';
import * as questoes from './questoes.js?v=5';
import * as lacunas from './lacunas.js?v=4';
import * as provas from './provas.js';

import * as radar from './radar.js';

import * as visual from './visual-v2.js?v=4';
import * as disciplina from './disciplina.js?v=4';
const TELAS = { edital, perfil, plano, questoes, lacunas, provas, radar, disciplina,
  inicio: { montar: visual.montar, render: visual.inicio },
  desempenho: { montar() {}, render(ctx) { visual.desempenho(ctx); } },
  acervo: { montar() {}, render(ctx) { edital.render(ctx); } },
  admin: { montar() {}, render() {} },
};

export function iniciarApp({ repo, modo, dados, provas: listaProvas, api = null }) {
  const { S, mudou } = normalizarEstado(dados);
  const ctx = {
    modo, repo, S, api,
    P: Array.isArray(listaProvas) ? listaProvas : [],
    ia: { disponivel: false },
    aba: 'inicio',
    _inc: undefined,
  };
  ctx.salvar = () => repo.salvar('dados', ctx.S);
  ctx.salvarP = () => { ctx._inc = undefined; return repo.salvar('provas', ctx.P); };
  ctx.incid = () => (ctx._inc !== undefined ? ctx._inc : (ctx._inc = incidencia(ctx.P)));
  ctx.topicos = () => listarTopicos(ctx.S, ctx.incid());
  ctx.achar = id => ctx.topicos().find(t => t.id === id);
  ctx.desenhar = () => linha.desenhar(ctx);
  // Mudou edital, horas, foco ou autoavaliação: refaz os dias fixos (mantém o que já foi feito hoje).
  ctx.replanejar = () => { liberarFuturo(ctx.S, hoje()); ctx.salvar(); };

  ctx.abrir = aba => {
    if (!Object.hasOwn(TELAS, aba)) aba = 'inicio';
    if (aba === 'disciplina' && !ctx.S.disc[ctx.disciplinaIdx]) aba = 'desempenho';
    ctx.aba = aba;
    document.querySelectorAll('.dt-nav button[data-tab], .dt-bottom button[data-tab]').forEach(b => b.setAttribute('aria-current', b.dataset.tab === aba ? 'page' : 'false'));
    document.querySelectorAll('#dtMain > section').forEach(s => { s.hidden = s.id !== aba; });
    visual.navegar(ctx);
    ctx.render();
  };

  ctx.abrirDisciplina = (idx, filtro = 'todos') => {
    if (!Number.isInteger(idx) || !ctx.S.disc[idx]) return;
    if (ctx.aba !== 'disciplina') ctx.disciplinaOrigem = ['inicio','lacunas','desempenho'].includes(ctx.aba) ? ctx.aba : 'desempenho';
    ctx.disciplinaIdx = idx;
    $('dtDiscFilter').value = filtro;
    ctx.abrir('disciplina');
    $('dtDiscTitle').focus({preventScroll:true});
  };
  ctx.render = () => {
    const S = ctx.S;
    $('sub').textContent = S.disc.length
      ? [S.cargo || 'Cargo não informado', BANCAS[S.banca].nome, S.prova ? 'prova em ' + isoParaBR(S.prova) : ''].filter(Boolean).join(' · ')
      : 'Comece pelo edital do seu concurso em Meus concursos.';
    visual.mapa(ctx);
    TELAS[ctx.aba].render(ctx);
    ctx.desenhar();
  };

  ctx.definirIA = ia => {
    ctx.ia = ia;
    Object.values(TELAS).forEach(t => t.aoMudarIA && t.aoMudarIA(ctx));
    ctx.render();
  };

  if (mudou) ctx.salvar();
  linha.montar(ctx);
  Object.values(TELAS).forEach(t => t.montar(ctx));
  ctx.abrir(visual.abaInicial());
  return ctx;
}
