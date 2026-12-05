// Aba 6: importação de provas reais e incidência.
import { $, esc, pct, cor, novoId, confirmar } from './util.js';
import { tid } from '../dominio/edital.js';
import { ehGabarito, cargoDe, parseGabarito, parear, dividirEmTrechos, novaProva, incorporarTrecho, finalizarProva } from '../dominio/provas.js';
import { lerPaginas, semTexto } from '../servicos/pdf.js';

async function lerCaderno(ctx, pages, nome, aviso) {
  const tops = ctx.topicos();
  const lista = tops.map((t, i) => `t${i} = ${t.d.nome} > ${t.t.nome}`).join('\n');
  const trechos = dividirEmTrechos(pages);
  const pr = novaProva(novoId(), nome);
  for (let i = 0; i < trechos.length; i++) {
    aviso(`separando itens (parte ${i + 1} de ${trechos.length})…`);
    incorporarTrecho(pr, await ctx.ia.separarTrecho(trechos[i], lista, i === 0), tops);
  }
  return finalizarProva(pr);
}

async function importar(ctx, arquivos) {
  const msg = $('provMsg');
  let ok = 0, falhas = 0;
  for (let k = 0; k < arquivos.length; k++) {
    const f = arquivos[k], pre = `Arquivo ${k + 1} de ${arquivos.length} (${f.name}): `;
    const aviso = t => { msg.textContent = pre + t; };
    try {
      const pages = await lerPaginas(f, (i, n) => aviso(`lendo página ${i} de ${n}…`));
      const txt = pages.join('\n');
      if (semTexto(txt)) throw 0;
      if (ehGabarito(txt)) {
        let resp = parseGabarito(txt);
        if (Object.keys(resp).length < 20 && ctx.ia.disponivel) { aviso('lendo gabarito com IA…'); resp = (await ctx.ia.lerGabarito(txt)) || resp; }
        if (Object.keys(resp).length < 10) throw 0;
        ctx.P.push({ id: novoId(), tipo: 'gab', nome: f.name, cargo: cargoDe(txt), resp });
      } else {
        if (!ctx.ia.disponivel) {
          msg.textContent = ctx.modo === 'portal'
            ? 'Separar os itens dos cadernos exige a IA, que ainda não está ligada nesta versão. Gabaritos já podem ser importados.'
            : 'Para separar os itens dos cadernos, autorize a IA da página (gere uma questão na aba Questões) e tente de novo.';
          falhas++; continue;
        }
        const pr = await lerCaderno(ctx, pages, f.name, aviso);
        if (!pr.itens.length) throw 0;
        ctx.P.push(pr);
      }
      parear(ctx.P);
      if (ctx.salvarP()) ok++;
      else { msg.textContent = 'O armazenamento do navegador ficou cheio. Remova algumas provas para importar outras.'; break; }
    } catch (e) {
      if (e && e.code === 'not_granted') { msg.textContent = 'A IA não foi autorizada nesta visualização.'; break; }
      falhas++;
    }
  }
  msg.textContent = `${ok} arquivo(s) importado(s)${falhas ? `, ${falhas} com falha (PDF sem texto ou fora do padrão)` : ''}.`;
}

export function montar(ctx) {
  $('provBtn').addEventListener('click', () => $('provArq').click());
  $('provArq').addEventListener('change', async () => {
    const fs = [...$('provArq').files];
    if (!fs.length) return;
    $('provBtn').disabled = true;
    await importar(ctx, fs);
    $('provBtn').disabled = false; $('provArq').value = '';
    render(ctx); ctx.desenhar();
  });
  $('provBody').addEventListener('change', e => {
    const id = e.target.dataset.gab;
    if (id == null) return;
    const p = ctx.P.find(x => x.id === id);
    if (!p) return;
    const v = e.target.value;
    ctx.P.forEach(x => { if (x.tipo === 'prova' && x.gab === v && v) x.gab = null; });
    p.gab = v || null;
    ctx.salvarP(); render(ctx);
  });
  $('provBody').addEventListener('click', e => {
    const b = e.target.closest('[data-rm]');
    if (!b || !confirmar(b)) return;
    ctx.P = ctx.P.filter(x => x.id !== b.dataset.rm);
    ctx.salvarP(); render(ctx); ctx.desenhar();
  });
}

export function render(ctx) {
  const P = ctx.P, S = ctx.S;
  const pv = P.filter(p => p.tipo === 'prova'), gb = P.filter(p => p.tipo === 'gab');
  const I = ctx.incid(), tops = ctx.topicos(), ids = new Set(tops.map(t => t.id));
  const itens = pv.reduce((a, p) => a + p.itens.length, 0);
  const cls = pv.reduce((a, p) => a + p.itens.filter(i => ids.has(i.top)).length, 0);
  $('provKpi').innerHTML = pv.length ? `<div><b>${pv.length}</b>provas</div><div><b>${itens}</b>itens</div><div><b>${itens ? pct(cls / itens) : '0%'}</b>classificados no edital atual</div><div><b>${pv.filter(p => p.gab).length}</b>com gabarito</div>` : '';
  const opt = p => '<option value="">sem gabarito</option>' + gb.map(g => `<option value="${esc(g.id)}" ${p.gab === g.id ? 'selected' : ''}>${esc(g.cargo || g.nome)}</option>`).join('');
  $('provBody').innerHTML = pv.length
    ? pv.map(p => `<tr><td>${esc([p.orgao, p.ano].filter(Boolean).join(' ') || p.nome)}<br><span class="small mute">${esc(p.cargo || p.nome)}</span></td><td class="n">${p.itens.length}</td><td class="n">${p.itens.filter(i => ids.has(i.top)).length}</td><td><select data-gab="${esc(p.id)}" aria-label="Gabarito desta prova" style="width:auto;max-width:240px">${opt(p)}</select></td><td><button class="btn alt" type="button" data-rm="${esc(p.id)}">Remover</button></td></tr>`).join('')
    : '<tr><td colspan="5" class="mute">Nenhuma prova importada ainda.</td></tr>';
  const soltos = gb.filter(g => !pv.some(p => p.gab === g.id));
  $('gabSoltos').textContent = soltos.length ? `Gabaritos sem prova associada: ${soltos.map(g => g.cargo || g.nome).join('; ')}.` : '';
  const totQ = S.disc.reduce((a, d) => a + d.q, 0) || 1;
  $('discInc').innerHTML = S.disc.map((d, i) => {
    const n = I ? d.top.reduce((a, t) => a + (I.c[tid(d, t)] || 0), 0) : 0;
    return `<tr><td><span class="dot" style="background:${cor(i)}"></span>${esc(d.nome)}</td><td class="n">${n}</td><td class="n">${I ? pct(n / I.tot) : '–'}</td><td class="n">${pct(d.q / totQ)}</td></tr>`;
  }).join('');
  $('topInc').innerHTML = I
    ? [...tops].filter(t => I.c[t.id]).sort((a, b) => I.c[b.id] - I.c[a.id]).slice(0, 15).map(t => `<tr><td>${esc(t.t.nome)}</td><td><span class="dot" style="background:${cor(t.i)}"></span>${esc(t.d.nome)}</td><td class="n">${I.c[t.id]}</td><td class="n">${t.inc.toFixed(1)}×</td></tr>`).join('')
    : '<tr><td colspan="4" class="mute">A incidência aparece a partir de 30 itens classificados.</td></tr>';
}
