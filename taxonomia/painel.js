// Painel de homologação da taxonomia (diztudo.kovags.com/taxonomia).
// Lê GET /taxonomia/painel da API (só o administrador) e desenha indicadores, gráfico e tabelas.
import { API_PADRAO, criarClienteApi } from '../js/dados/api.js?v=tx2';

const $ = id => document.getElementById(id);
const fmt = v => (v === null || v === undefined || v === '') ? '–' : Number(v).toLocaleString('pt-BR');
const el = (tag, props = {}, filhos = []) => {
  const e = document.createElement(tag);
  for (const [k, v] of Object.entries(props)) {
    if (k === 'class') e.className = v; else if (k === 'text') e.textContent = v; else e.setAttribute(k, v);
  }
  for (const f of filhos) e.append(f);
  return e;
};

function baseApi() {
  const q = new URLSearchParams(location.search);
  const local = ['localhost', '127.0.0.1'].includes(location.hostname);
  const pedida = q.get('api');
  if (local && pedida && /^https?:\/\//.test(pedida)) return pedida.replace(/\/$/, '');
  return API_PADRAO;
}

// Tabela ordenável: cols = [{campo, titulo, tipo: 'n'|'c'|undefined}]
function tabela(tab, cols, linhas, { destaque, vazio = 'Nada a mostrar.' } = {}) {
  let ordem = tab._ordem || null;
  const desenhar = () => {
    const ls = [...linhas];
    if (ordem) {
      const { campo, dir, n } = ordem;
      ls.sort((a, b) => (n ? (Number(a[campo]) - Number(b[campo])) : String(a[campo] ?? '').localeCompare(String(b[campo] ?? ''), 'pt-BR')) * dir);
    }
    const thead = el('thead', {}, [el('tr', {}, cols.map(c => {
      const th = el('th', { class: c.tipo === 'n' ? 'n' : '', scope: 'col', text: c.titulo });
      if (ordem && ordem.campo === c.campo) th.setAttribute('aria-sort', ordem.dir > 0 ? 'ascending' : 'descending');
      th.addEventListener('click', () => {
        const dir = ordem && ordem.campo === c.campo ? -ordem.dir : (c.tipo === 'n' ? -1 : 1);
        ordem = tab._ordem = { campo: c.campo, dir, n: c.tipo === 'n' };
        desenhar();
      });
      return th;
    }))]);
    const tbody = el('tbody');
    if (!ls.length) tbody.append(el('tr', {}, [el('td', { colspan: String(cols.length), class: 'mute', text: vazio })]));
    for (const l of ls) {
      const tr = el('tr', destaque && destaque(l) ? { class: 'hl' } : {});
      for (const c of cols) tr.append(el('td', { class: c.tipo || '', text: c.tipo === 'n' ? fmt(l[c.campo]) : (l[c.campo] ?? '') }));
      tbody.append(tr);
    }
    tab.replaceChildren(thead, tbody);
  };
  desenhar();
}

function kpis(t, abrir) {
  const itens = [
    ['Disciplinas', t.disciplinas, 'no catálogo'],
    ['Conceitos', t.conceitos, `${fmt(t.folhas)} folhas elegíveis`],
    ['Conceitos novos', t.novos, 'criados na Etapa 3'],
    ['Aliases N:N', t.aliases, 'apontam para um canônico'],
    ['Pares confirmados', t.pares_confirmados, `de ${fmt(t.pares)} pares`],
    ['Ocorrências em editais', t.ocorrencias, 'soma dos tópicos cobertos'],
    ['Chaves órfãs', t.orfas, 'chaves sem conceito no catálogo'],
    ['Homologados', t.homologados, 'pares com data de homologação'],
  ];
  const tipos=['disciplinas','conceitos','novos','aliases','confirmados','ocorrencias','orfas','homologados'];
  $('kpis').replaceChildren(...itens.map(([rot, v, nota], i) => {
    const b = el('b', { text: fmt(v) });
    if (i === 6 && Number(v) === 0) b.classList.add('tx-ok');
    const btn=el('button',{type:'button','aria-haspopup':'dialog','data-tipo':tipos[i]},[el('span',{class:'tx-rot',text:rot}),el('span',{class:'tx-arrow','aria-hidden':'true',text:'↗'}),b,nota]);
    btn.addEventListener('click',()=>abrir(tipos[i],rot));
    return btn;
  }));
  const pend = Number(t.pares) - Number(t.homologados);
  $('lede').textContent = `${fmt(t.pares_confirmados)} de ${fmt(t.pares)} pares tópico→conceito estão confirmados, com ${fmt(t.orfas)} chaves órfãs. `
    + (Number(t.homologados) ? `Já homologados: ${fmt(t.homologados)}; faltam ${fmt(pend)}.` : 'Nenhum par foi homologado ainda.');
}

function grafico(disciplinas) {
  const box = $('graf');
  const rows = [...disciplinas].sort((a, b) => b.ocorrencias - a.ocorrencias).slice(0, 20);
  const desenhar = () => {
    const W = Math.max(280, box.clientWidth), rowH = 36, H = rows.length * rowH;
    const max = Math.max(1, ...rows.map(r => r.ocorrencias));
    const larg = v => (W - 70) * v / max;
    const NS = 'http://www.w3.org/2000/svg';
    const svg = document.createElementNS(NS, 'svg');
    svg.setAttribute('viewBox', `0 0 ${W} ${H}`); svg.setAttribute('height', H);
    svg.setAttribute('role', 'img'); svg.setAttribute('aria-label', 'Barras horizontais das 20 disciplinas com mais ocorrências nos editais');
    const tip = el('div', { class: 'tx-tip' }); tip.hidden = true;
    rows.forEach((r, i) => {
      const g = document.createElementNS(NS, 'g'); g.setAttribute('transform', `translate(0,${i * rowH})`);
      const mk = (tag, at, txt) => { const e = document.createElementNS(NS, tag); for (const [k, v] of Object.entries(at)) e.setAttribute(k, v); if (txt) e.textContent = txt; g.append(e); return e; };
      const nome = r.nome.length > 64 ? r.nome.slice(0, 62) + '…' : r.nome;
      mk('text', { x: 0, y: 12, class: 'lbl' }, `${r.codigo} – ${nome}`);
      const w = larg(r.ocorrencias);
      mk('rect', { x: 0, y: 17, height: 12, rx: 2, width: Math.max(1, w), style: 'fill:var(--roxo2)' });
      const w3 = r.pares ? w * r.pares_etapa3 / r.pares : 0;
      if (w3 > 0) mk('rect', { x: 0, y: 17, height: 12, rx: 2, width: w3, style: 'fill:var(--green)' });
      mk('text', { x: w + 6, y: 28 }, fmt(r.ocorrencias));
      const alvo = mk('rect', { x: 0, y: 0, width: W, height: rowH, style: 'fill:transparent' });
      alvo.addEventListener('pointermove', ev => {
        const bb = box.getBoundingClientRect();
        tip.replaceChildren(el('b', { text: r.nome }),
          el('div', { text: `Ocorrências: ${fmt(r.ocorrencias)}` }),
          el('div', { text: `Pares: ${fmt(r.pares)} (Etapa 3: ${fmt(r.pares_etapa3)})` }),
          el('div', { text: `Conceitos: ${fmt(r.pais)} pais, ${fmt(r.folhas)} folhas, ${fmt(r.novos)} novos` }));
        tip.hidden = false;
        const x = ev.clientX - bb.left, y = ev.clientY - bb.top;
        tip.style.left = Math.min(Math.max(0, x + 12), bb.width - tip.offsetWidth) + 'px';
        tip.style.top = (y + 14) + 'px';
      });
      alvo.addEventListener('pointerleave', () => { tip.hidden = true; });
      svg.append(g);
    });
    box.replaceChildren(svg, tip);
  };
  desenhar();
  let ultimo = box.clientWidth;
  new ResizeObserver(() => { if (Math.abs(box.clientWidth - ultimo) > 8) { ultimo = box.clientWidth; desenhar(); } }).observe(box);
}

function secaoDisciplinas(ds) {
  const areas = [...new Set(ds.map(d => d.area).filter(Boolean))].sort((a, b) => a.localeCompare(b, 'pt-BR'));
  $('fArea').append(...areas.map(a => new Option(a, a)));
  const cols = [
    { campo: 'codigo', titulo: 'Código', tipo: 'c' }, { campo: 'nome', titulo: 'Disciplina' }, { campo: 'area', titulo: 'Área' },
    { campo: 'pais', titulo: 'Pais', tipo: 'n' }, { campo: 'folhas', titulo: 'Folhas', tipo: 'n' }, { campo: 'novos', titulo: 'Novos', tipo: 'n' },
    { campo: 'aliases', titulo: 'Aliases', tipo: 'n' }, { campo: 'pares', titulo: 'Pares', tipo: 'n' }, { campo: 'ocorrencias', titulo: 'Ocorrências', tipo: 'n' },
    { campo: 'pares_etapa3', titulo: 'Pares Etapa 3', tipo: 'n' }, { campo: 'pares_nivel_disc', titulo: 'Nível disciplina', tipo: 'n' },
    { campo: 'origem', titulo: 'Origem' },
  ];
  const filtrar = () => {
    const a = $('fArea').value, q = $('fDisc').value.trim().toLowerCase();
    tabela($('tDisc'), cols, ds.filter(d => (!a || d.area === a) && (!q || `${d.codigo} ${d.nome}`.toLowerCase().includes(q))),
      { destaque: d => d.novos > 0, vazio: 'Nenhuma disciplina com esse filtro.' });
  };
  $('fArea').addEventListener('change', filtrar);
  $('fDisc').addEventListener('input', filtrar);
  filtrar();
}

function secaoNovos(ns) {
  const ds = [...new Set(ns.map(n => n.disciplina))].sort();
  $('fNovosDisc').append(...ds.map(d => new Option(d, d)));
  const cols = [
    { campo: 'disciplina', titulo: 'Disc.', tipo: 'c' }, { campo: 'codigo', titulo: 'Código', tipo: 'c' }, { campo: 'nome', titulo: 'Conceito' },
    { campo: 'papel', titulo: 'Papel' }, { campo: 'pai_nome', titulo: 'Pai' }, { campo: 'pares', titulo: 'Pares', tipo: 'n' },
    { campo: 'ocorrencias', titulo: 'Ocorrências', tipo: 'n' },
  ];
  const filtrar = () => {
    const d = $('fNovosDisc').value, q = $('fNovos').value.trim().toLowerCase();
    tabela($('tNovos'), cols, ns.filter(n => (!d || n.disciplina === d) && (!q || `${n.nome} ${n.pai_nome}`.toLowerCase().includes(q))),
      { vazio: 'Nenhum conceito com esse filtro.' });
  };
  $('fNovosDisc').addEventListener('change', filtrar);
  $('fNovos').addEventListener('input', filtrar);
  filtrar();
}

function detalhePainel(api){
  const dlg=$('txDetalhe'), status=$('txStatus'), lista=$('txRegistros'), ant=$('txAnterior'), prox=$('txProxima');
  let tipo='', pagina=1, busca='', ctrl=null, seq=0;
  const campos={
    disciplinas:[['codigo','Código'],['area','Área'],['situacao','Situação']],
    conceitos:[['disciplina_nome','Disciplina'],['codigo','Código'],['papel','Tipo'],['assunto','Assunto'],['situacao','Situação']],
    novos:[['disciplina_nome','Disciplina'],['codigo','Código'],['papel','Tipo'],['assunto','Assunto'],['situacao','Situação']],
    aliases:[['disciplina_nome','Disciplina'],['codigo','Código'],['canonico_nome','Canônico'],['canonico','Chave canônica']],
    confirmados:[['id','ID'],['rotulo','Bloco'],['chaves','Vínculos'],['ocorrencias','Ocorrências'],['situacao','Situação']],
    ocorrencias:[['id','ID'],['rotulo','Bloco'],['ocorrencias','Ocorrências'],['chaves','Vínculos'],['situacao','Situação']],
    homologados:[['id','ID'],['rotulo','Bloco'],['chaves','Vínculos'],['ocorrencias','Ocorrências'],['homologado_em','Homologado em']],
    orfas:[['id','ID'],['rotulo','Bloco'],['chave','Chave órfã']]
  };
  async function carregar(p){
    ctrl?.abort();const atual=++seq;ctrl=new AbortController();const timer=setTimeout(()=>ctrl.abort(),20000);
    ant.disabled=prox.disabled=true;lista.replaceChildren();$('txPagina').textContent='';status.textContent='Carregando…';
    try{
      const q=new URLSearchParams({detalhe:tipo,busca,pagina:String(p)});
      const r=await api.chamar('GET','/taxonomia/painel?'+q,undefined,{signal:ctrl.signal});
      if(atual!==seq||!dlg.open)return;
      if(r?.tipo!==tipo||!Array.isArray(r.linhas))throw new Error('Detalhamento indisponível nesta versão da API.');
      pagina=Number(r.pagina);const total=Number(r.total), paginas=Math.max(1,Math.ceil(total/Number(r.limite)));
      status.textContent=total?fmt(total)+' registros':'Nenhum registro encontrado.';
      $('txPagina').textContent=pagina+' / '+paginas;ant.disabled=pagina<=1;prox.disabled=pagina>=paginas;
      lista.replaceChildren(...r.linhas.map(l=>{
        const dl=el('dl');
        for(const [k,rot] of campos[tipo]){
          if(l[k]===null||l[k]===undefined||l[k]==='')continue;
          const v=k==='ocorrencias'?fmt(l[k]):k==='homologado_em'?new Date(l[k]).toLocaleString('pt-BR'):String(l[k]);
          dl.append(el('dt',{text:rot}),el('dd',{text:v}));
        }
        return el('article',{class:'tx-record'},[el('h3',{text:l.nome||l.texto||'Registro'}),dl]);
      }));
    }catch(e){if(atual===seq&&dlg.open)status.textContent='Não foi possível carregar. '+e.message;}
    finally{clearTimeout(timer);}
  }
  $('txFechar').addEventListener('click',()=>dlg.close());
  dlg.addEventListener('close',()=>{++seq;ctrl?.abort();});
  $('txBuscaForm').addEventListener('submit',e=>{e.preventDefault();busca=$('txBusca').value.trim();carregar(1);});
  ant.addEventListener('click',()=>carregar(pagina-1));prox.addEventListener('click',()=>carregar(pagina+1));
  return (t,rot)=>{tipo=t;busca='';$('txBusca').value='';$('txTitulo').textContent=rot;dlg.showModal();carregar(1);};
}

async function iniciar() {
  const api = criarClienteApi(baseApi());
  const gmsg = $('gateMsg'), gbtn = $('entrar');
  gbtn.addEventListener('click', () => { gbtn.disabled = true; gmsg.textContent = 'Abrindo o Google…'; location.assign(api.urlLogin(location.href)); });
  const repetir=$('repetir');repetir.addEventListener('click',()=>location.reload());
  const ctrl=new AbortController(), limite=setTimeout(()=>ctrl.abort(),20000);
  let d;
  try {
    gmsg.textContent = 'Carregando a taxonomia…';
    d = await api.chamar('GET', '/taxonomia/painel', undefined, {signal:ctrl.signal});
    if(!d||!d.totais||!Array.isArray(d.disciplinas))throw new Error('Resposta inválida do painel.');
  } catch (e) {
    if (e.status === 401) { gmsg.textContent = 'Acesso restrito. Entre com a sua conta Google.'; gbtn.hidden = false; }
    else if (e.status === 403) gmsg.textContent = 'Esta conta não tem acesso ao painel da taxonomia.';
    else if (e.status === 404) gmsg.textContent = 'A API ainda não tem o painel. Implante a versão mais recente no cPanel.';
    else gmsg.textContent = 'Não foi possível carregar: ' + e.message;
    repetir.hidden=e.status===401||e.status===403;
    return;
  } finally {clearTimeout(limite);}
  $('gate').hidden = true;
  $('painel').hidden = false;
  kpis(d.totais || {}, detalhePainel(api));
  grafico(d.disciplinas || []);
  secaoDisciplinas(d.disciplinas || []);
  tabela($('tCan'), [
    { campo: 'alias', titulo: 'Alias', tipo: 'c' }, { campo: 'alias_nome', titulo: 'Nome do alias' },
    { campo: 'canonico', titulo: 'Canônico', tipo: 'c' }, { campo: 'canonico_nome', titulo: 'Nome do canônico' },
    { campo: 'pares_alias', titulo: 'Pares no alias', tipo: 'n' }, { campo: 'pares_canonico', titulo: 'Pares no canônico', tipo: 'n' },
  ], d.canonicos || [], { vazio: 'Nenhum alias marcado.' });
  secaoNovos(d.novos || []);
  tabela($('tGen'), [
    { campo: 'id', titulo: 'Id', tipo: 'c' }, { campo: 'rotulo', titulo: 'Bloco do edital' }, { campo: 'texto', titulo: 'Tópico' },
    { campo: 'chaves', titulo: 'Chave', tipo: 'c' }, { campo: 'ocorrencias', titulo: 'Ocorrências', tipo: 'n' },
  ], d.genericos || [], { vazio: 'Nenhum par genérico.' });
  if (d.gerado_em) $('gerado').textContent = 'Dados lidos do banco em ' + new Date(d.gerado_em).toLocaleString('pt-BR') + '.';
}

iniciar();
