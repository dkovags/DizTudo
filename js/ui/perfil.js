// Aba 2: horas, datas especiais, autoavaliação e material de estudo.
import { $, esc, num, cor, DIAS, novoId, confirmar } from './util.js';
import { ds, deISO, hoje, isoParaBR } from '../dominio/datas.js';
import { lerIndice, sugerirTopicos, acharAula } from '../dominio/material.js';

function rHoras(S) {
  $('horas').innerHTML = [1, 2, 3, 4, 5, 6, 0].map(i => `<div><label for="h${i}">${DIAS[i]}</label><input id="h${i}" data-d="${i}" type="number" min="0" max="14" step="0.5" value="${S.horas[i]}"></div>`).join('');
}

function rExcecoes(S) {
  const h = ds(hoje());
  const ks = Object.keys(S.horasDia).filter(k => k >= h).sort();
  $('excList').innerHTML = ks.length
    ? ks.map(k => {
      const d = deISO(k);
      return `<div class="blk" style="grid-template-columns:1fr auto"><span><b>${DIAS[d.getDay()]} ${isoParaBR(k)}</b> · ${num(S.horasDia[k])} h${S.horasDia[k] ? '' : ' (folga)'} <span class="small mute">em vez de ${num(S.horas[d.getDay()])} h</span></span><button class="btn alt" type="button" data-exc="${k}">Remover</button></div>`;
    }).join('')
    : '<p class="small mute">Nenhuma data com horário especial.</p>';
}

function rAuto(S) {
  $('autoBody').innerHTML = S.disc.map((d, i) => `<tr><td><span class="dot" style="background:${cor(i)}"></span>${esc(d.nome)}</td><td><select data-a="${i}" aria-label="Domínio em ${esc(d.nome)}" style="width:auto">${[1, 2, 3, 4, 5].map(v => `<option ${v == d.auto ? 'selected' : ''}>${v}</option>`).join('')}</select></td><td><input type="checkbox" data-m="${i}" ${d.material ? 'checked' : ''} style="width:24px;min-height:24px" aria-label="Tenho material de ${esc(d.nome)}"></td></tr>`).join('');
}

function rMaterial(ctx) {
  const S = ctx.S;
  const cur = $('matDisc').value;
  $('matDisc').innerHTML = '<option value="">Várias disciplinas</option>' + S.disc.map(d => `<option ${d.nome === cur ? 'selected' : ''}>${esc(d.nome)}</option>`).join('');
  const tops = ctx.topicos();
  const nomeT = id => { const t = tops.find(x => x.id === id); return t ? t.t.nome : id.split('::')[1] || id; };
  $('matList').innerHTML = S.materiais.map(m => {
    const opts = tops.filter(t => !m.disc || t.d.nome === m.disc).map(t => `<option value="${esc(t.id)}">${esc(m.disc ? t.t.nome : t.d.nome + ' – ' + t.t.nome)}</option>`).join('');
    const assoc = m.aulas.filter(a => a.tops.length).length;
    const feitas = m.aulas.filter(a => S.aulaFeita[a.id]).length;
    return `<div class="curso"><div class="row" style="justify-content:space-between;margin:0 0 6px"><span><b>${esc(m.nome)}</b><br><span class="small mute">${esc(m.disc || 'Várias disciplinas')} · ${m.aulas.length} aulas · ${assoc} associadas · ${feitas} estudadas</span></span><span class="row" style="margin:0">${ctx.ia.disponivel ? `<button class="btn alt" type="button" data-ia="${m.id}">Refinar com IA</button>` : ''}<button class="btn alt" type="button" data-rmc="${m.id}">Remover</button></span></div>
    <div class="scroll"><table><tbody>${m.aulas.map(a => `<tr><td style="width:34px"><input type="checkbox" data-feita="${a.id}" ${S.aulaFeita[a.id] ? 'checked' : ''} aria-label="Aula estudada" style="width:22px;min-height:22px"></td><td>${a.link ? `<a href="${esc(a.link)}" target="_blank" rel="noopener">${esc(a.titulo)}</a>` : esc(a.titulo)}${a.tops.length ? '' : ' <span class="small no">sem tópico</span>'}
      <div class="chips">${a.tops.map(t => `<button type="button" data-rt="${a.id}" data-t="${esc(t)}" aria-pressed="true" title="Remover associação">${esc(nomeT(t))} ×</button>`).join('')}<select data-at="${a.id}" aria-label="Associar tópico"><option value="">+ tópico</option>${opts}</select></div></td></tr>`).join('')}</tbody></table></div></div>`;
  }).join('');
}

export function montar(ctx) {
  const S = () => ctx.S;
  montarPrivacidade(ctx);

  $('horas').addEventListener('change', e => {
    const i = e.target.dataset.d;
    if (i == null) return;
    S().horas[i] = Math.max(0, +e.target.value || 0);
    ctx.replanejar();
  });

  $('excAdd').addEventListener('click', () => {
    const k = $('excData').value, v = $('excH').value;
    if (!k || v === '') { $('excMsg').textContent = 'Informe a data e as horas.'; return; }
    if (k < ds(hoje())) { $('excMsg').textContent = 'Escolha uma data a partir de hoje.'; return; }
    S().horasDia[k] = Math.max(0, Math.min(16, +v || 0));
    ctx.replanejar();
    $('excData').value = ''; $('excH').value = '';
    $('excMsg').textContent = 'Horário atualizado.';
    rExcecoes(S());
  });
  $('excList').addEventListener('click', e => {
    const b = e.target.closest('[data-exc]');
    if (!b) return;
    delete S().horasDia[b.dataset.exc];
    ctx.replanejar(); rExcecoes(S());
  });

  $('autoBody').addEventListener('change', e => {
    const a = e.target.dataset.a, m = e.target.dataset.m;
    if (a != null) S().disc[a].auto = +e.target.value;
    if (m != null) S().disc[m].material = e.target.checked;
    ctx.replanejar(); ctx.desenhar();
  });

  $('matAdd').addEventListener('click', () => {
    if (!S().disc.length) { $('matMsg').textContent = 'Selecione um concurso primeiro.'; return; }
    const disc = $('matDisc').value;
    const aulas = lerIndice($('matTxt').value, $('matLink').value.trim(), novoId);
    if (!aulas.length) { $('matMsg').textContent = 'Informe pelo menos uma aula.'; return; }
    const tops = ctx.topicos();
    aulas.forEach(a => { a.tops = sugerirTopicos(a.titulo, tops, disc); });
    const assoc = aulas.filter(a => a.tops.length).length;
    S().materiais.push({ id: novoId(), nome: $('matNome').value.trim() || disc || 'Curso', disc, aulas });
    ctx.salvar();
    $('matTxt').value = ''; $('matNome').value = ''; $('matLink').value = '';
    $('matMsg').textContent = `${aulas.length} aulas · ${assoc} associadas.`;
    $('pfAdicionarCurso').open=false;$('pfMateriais').open=true;
    rMaterial(ctx);
  });

  $('matList').addEventListener('change', e => {
    const t = e.target;
    if (t.dataset.feita) {
      if (t.checked) S().aulaFeita[t.dataset.feita] = 1; else delete S().aulaFeita[t.dataset.feita];
      ctx.salvar(); rMaterial(ctx); return;
    }
    if (t.dataset.at && t.value) {
      const a = acharAula(S(), t.dataset.at);
      if (a && !a.tops.includes(t.value)) a.tops.push(t.value);
      ctx.salvar(); rMaterial(ctx);
    }
  });

  $('matList').addEventListener('click', async e => {
    const b = e.target.closest('button');
    if (!b) return;
    if (b.dataset.rt) {
      const a = acharAula(S(), b.dataset.rt);
      if (a) a.tops = a.tops.filter(x => x !== b.dataset.t);
      ctx.salvar(); rMaterial(ctx); return;
    }
    if (b.dataset.rmc) {
      if (!confirmar(b, 'Confirmar remoção')) return;
      S().materiais = S().materiais.filter(m => m.id !== b.dataset.rmc);
      ctx.salvar(); rMaterial(ctx); return;
    }
    if (b.dataset.ia && ctx.ia.disponivel) {
      const m = S().materiais.find(x => x.id === b.dataset.ia);
      if (!m) return;
      b.disabled = true; b.textContent = 'Associando…';
      const tops = ctx.topicos().filter(t => !m.disc || t.d.nome === m.disc);
      const assoc = await ctx.ia.associarAulas(tops.map((t, i) => `t${i} = ${t.d.nome} > ${t.t.nome}`).join('\n'), m.aulas.map((a, i) => `a${i} = ${a.titulo}`).join('\n'));
      if (assoc) {
        m.aulas.forEach((a, i) => {
          const v = assoc['a' + i];
          if (Array.isArray(v)) a.tops = v.filter(x => /^t\d+$/.test(x) && tops[+x.slice(1)]).map(x => tops[+x.slice(1)].id).slice(0, 3);
        });
        ctx.salvar();
        $('matMsg').textContent = 'Associação refinada com IA. Confira.';
      } else $('matMsg').textContent = 'Não foi possível refinar agora. Tente de novo.';
      rMaterial(ctx);
    }
  });
}

function montarPrivacidade(ctx){
  const local=ctx.modo==='prototipo';
  $('pfBackupLocal').hidden=!local;
  if(local){
    $('bkDesc').textContent=ctx.repo.descricao;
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
  
  }
  $('pfExportar').addEventListener('click',()=>{
    try {
      const blob=new Blob([JSON.stringify({versao:1,exportadoEm:new Date().toISOString(),dados:ctx.S,provas:ctx.P},null,2)],{type:'application/json'});
      const url=URL.createObjectURL(blob),a=document.createElement('a');
      a.href=url;a.download='diztudo-meus-dados-'+ds(hoje())+'.json';document.body.append(a);a.click();a.remove();setTimeout(()=>URL.revokeObjectURL(url),1000);
    } catch(e){$('bkMsg').textContent='Não foi possível exportar os dados.';}
  });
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
  $('pfSemEdital').hidden=!!ctx.S.disc.length;
  rHoras(ctx.S); rExcecoes(ctx.S); rAuto(ctx.S); rMaterial(ctx);
}
