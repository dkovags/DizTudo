// Aba 1: edital e banca.
import { $, esc, linkSeguro } from './util.js';
import { BANCAS } from '../dominio/bancas.js';
import { parseEdital, contarTopicos, buscarEditais } from '../dominio/edital.js';
import { isoParaBR } from '../dominio/datas.js';
import { EDITAIS, EXEMPLO } from '../dados/catalogo.js';
import { lerTexto, semTexto } from '../servicos/pdf.js';
import * as acervo from './acervo.js';
import * as incidencia from './incidencia.js';
import * as resumos from './resumos.js';

function estadoAplicar(ctx) {
  const S = ctx.S;
  const mud = $('prog').value.trim() !== String(S.prog || '').trim();
  $('aplicar').disabled = !mud;
  $('aplicar').textContent = mud ? 'Aplicar edital' : (S.disc.length ? 'Edital aplicado' : 'Aplicar edital');
  $('irPerfil').hidden = mud || !S.disc.length;
}

function resumo(disc) {
  return `${disc.length} disciplinas, ${contarTopicos(disc)} tópicos`;
}

function rBusca() {
  const r = buscarEditais(EDITAIS, BANCAS, $('buscaEd').value);
  $('buscaRes').innerHTML = r.length
    ? r.map(e => `<div class="blk" style="grid-template-columns:1fr auto"><span><b>${esc(e.orgao)}</b> – ${esc(e.cargo)}<br><span class="k">${esc(BANCAS[e.banca].nome)} · prova em ${isoParaBR(e.prova)} · ${esc(e.situacao)} · <a href="${esc(e.fonte)}" target="_blank" rel="noopener">edital oficial</a></span></span><button class="btn" type="button" data-ed="${esc(e.id)}">Usar</button></div>`).join('')
    : '<p class="small mute">Nenhum edital com esses termos no catálogo.</p>';
}

function rLink() {
  const u = $('link').value.trim(), ok = linkSeguro(u);
  $('abrirLink').href = ok ? u : '#';
  $('abrirLink').setAttribute('aria-disabled', !ok);
  $('abrirLink').style.opacity = ok ? 1 : 0.45;
}

export function montar(ctx) {
  const S = () => ctx.S;
  $('banca').innerHTML = Object.entries(BANCAS).map(([k, b]) => `<option value="${k}">${b.nome}</option>`).join('');
  $('cargo').value = S().cargo; $('banca').value = S().banca; $('prova').value = S().prova; $('prog').value = S().prog;
  $('link').value = S().link || ''; $('cargoAlvo').value = S().cargoAlvo || '';
  if (!S().disc.length && S().prog) { S().disc = parseEdital(S().prog); ctx.salvar(); }

  ['cargo', 'banca', 'prova'].forEach(id => $(id).addEventListener('change', () => { S()[id] = $(id).value; if (id === 'prova') ctx.replanejar(); ctx.salvar(); ctx.render(); }));

  $('prog').addEventListener('input', () => {
    estadoAplicar(ctx);
    if (!$('aplicar').disabled) $('editalMsg').textContent = 'Há alterações no conteúdo. Clique em Aplicar edital para usá-las.';
  });
  $('irPerfil').addEventListener('click', () => { ctx.abrir('perfil'); window.scrollTo({ top: 0, behavior: 'smooth' }); });

  $('aplicar').addEventListener('click', () => {
    const d = parseEdital($('prog').value, S().disc);
    if (!d.length) { $('editalMsg').textContent = 'Nenhuma linha no formato esperado (Disciplina | nº de questões: tópico; tópico). Confira o texto.'; return; }
    Object.assign(S(), { prog: $('prog').value, cargo: $('cargo').value.trim(), banca: $('banca').value, prova: $('prova').value, disc: d });
    ctx.replanejar();
    $('editalMsg').textContent = `Edital aplicado: ${resumo(d)}. O plano, as questões e a linha de disciplinas já usam este edital.`;
    ctx.render(); estadoAplicar(ctx);
  });

  $('exemplo').addEventListener('click', () => {
    $('prog').value = EXEMPLO;
    if (!$('cargo').value) $('cargo').value = 'Analista Judiciário – Área Judiciária (exemplo)';
    $('editalMsg').textContent = 'Exemplo preenchido. Clique em Aplicar edital.';
    estadoAplicar(ctx);
  });

  $('buscaEd').addEventListener('input', rBusca);
  $('buscaRes').addEventListener('click', ev => {
    const b = ev.target.closest('[data-ed]');
    const e = b && EDITAIS.find(x => x.id === b.dataset.ed);
    if (!e) return;
    Object.assign(S(), { cargo: e.orgao + ' – ' + e.cargo, banca: e.banca, prova: e.prova, prog: e.prog, alvo: null });
    S().disc = parseEdital(e.prog, S().disc);
    $('cargo').value = S().cargo; $('banca').value = e.banca; $('prova').value = e.prova; $('prog').value = e.prog;
    ctx.replanejar();
    $('editalMsg').textContent = `Edital aplicado: ${resumo(S().disc)}. Confira e ajuste se precisar.`;
    ctx.render(); estadoAplicar(ctx);
  });

  // Carregar o edital: link de referência e leitura do PDF no navegador.
  $('link').addEventListener('input', () => { S().link = $('link').value.trim(); ctx.salvar(); rLink(); });
  $('cargoAlvo').addEventListener('change', () => { S().cargoAlvo = $('cargoAlvo').value.trim(); ctx.salvar(); });
  $('abrirLink').addEventListener('click', e => { if (!linkSeguro($('link').value.trim())) e.preventDefault(); });
  $('arqBtn').addEventListener('click', () => $('arq').click());
  $('arq').addEventListener('change', async () => {
    const f = $('arq').files[0];
    if (!f) return;
    $('arqBtn').disabled = true;
    try {
      const txt = await lerTexto(f, (i, n) => { $('arqMsg').textContent = `Lendo página ${i} de ${n}…`; });
      if (semTexto(txt)) throw { code: 'vazio' };
      $('bruto').value = txt;
      $('arqMsg').textContent = `${f.name}: ${Math.round(txt.length / 1000)} mil caracteres lidos.${ctx.ia.disponivel ? ' Agora clique em Extrair estrutura com IA.' : ''}`;
    } catch (e) {
      $('arqMsg').textContent = e && e.code === 'vazio' ? 'O PDF parece ser imagem escaneada, sem texto. Tente outra versão do edital.' : 'Não consegui ler o arquivo.';
    }
    $('arqBtn').disabled = false; $('arq').value = '';
  });

  // texto colado ou enviado à mão deixa de ser o edital do acervo (a estrutura extraída não é gravada para os outros)
  $('bruto').addEventListener('input', () => { ctx.editalAcervo = null; });

  $('extrair').addEventListener('click', async () => {
    const txt = $('bruto').value.trim();
    if (!txt || !ctx.ia.disponivel) return;
    $('extrair').disabled = true; $('extrMsg').textContent = 'Extraindo…';
    try {
      const r = await ctx.ia.extrairEdital(txt, S().cargoAlvo);
      if (!aplicarEstrutura(ctx, r)) throw 0;
      // edital do acervo: grava a estrutura (com os blocos) para o próximo candidato do mesmo cargo não gastar IA
      const ea = ctx.editalAcervo;
      if (ea && ctx.api) {
        ctx.api.chamar('POST', '/acervo/editais/' + encodeURIComponent(ea.id) + '/estrutura',
          { cargo: S().cargoAlvo || r.cargo || '', disciplinas: r.disciplinas }).catch(() => {});
      }
      $('extrMsg').textContent = 'Pronto. Confira o campo acima e clique em Aplicar edital.';
    } catch (e) { $('extrMsg').textContent = 'Não consegui extrair. Tente colar só o anexo de conteúdos.'; }
    $('extrair').disabled = false;
  });

  acervo.montar(ctx);
  incidencia.montar(ctx);
  resumos.montar(ctx);
  rBusca(); rLink(); estadoAplicar(ctx);
}

/**
 * Preenche o conteúdo programático a partir da estrutura do edital (extraída pela IA ou já gravada no acervo):
 * {cargo, banca, dataProva, disciplinas:[{nome, bloco, nomeBloco, questoes, topicos}]}. Devolve false se vier vazia.
 */
export function aplicarEstrutura(ctx, r) {
  const S = () => ctx.S;
  const ds2 = (r && r.disciplinas) || [];
  if (!ds2.length) return false;
  $('prog').value = ds2.map(d => `${String(d.nome).replace(/[|:]/g, ' ')} | ${parseInt(d.questoes) || 10}: ${(d.topicos || []).map(t => String(t).replace(/;/g, ',')).join('; ')}`).join('\n');
  if (r.cargo) $('cargo').value = S().cargo = String(r.cargo);
  if (BANCAS[r.banca]) $('banca').value = S().banca = r.banca;
  // concurso já realizado: a data do edital antigo não vale; o plano segue o prazo escolhido
  const realizado = S().alvo && S().alvo.modo === 'realizados';
  if (!realizado && /^\d{4}-\d\d-\d\d$/.test(r.dataProva || '') && r.dataProva >= new Date().toISOString().slice(0, 10)) $('prova').value = S().prova = r.dataProva;
  ctx.salvar();
  estadoAplicar(ctx);
  return true;
}

export function aoMudarIA(ctx) {
  $('extrair').hidden = $('iaBox').hidden = !ctx.ia.disponivel;
}

export function render(ctx) { acervo.render(ctx); }
