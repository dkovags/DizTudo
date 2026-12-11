// Mapa de metrô: estações coloridas, percentual medido no centro e nome completo na diagonal.
import { $, esc, pct, cor } from './util.js';
import { dominioMedido } from '../dominio/proficiencia.js';

const ANGULO = 45;
const PROJ = Math.SQRT1_2;

// Abreviação apenas visual: não modifica os nomes nem identificadores do edital.
export function linhasRotulo(nome, limite=25) {
  return String(nome).trim().split(/\s+e\s+/i).map(parte=>{
    const p=parte.trim()
      .replace(/\bLíngua Portuguesa\b/gi,'Português')
      .replace(/\bLíngua Inglesa\b/gi,'Inglês')
      .replace(/\bTecnologia da Informação\b/gi,'TI')
      .replace(/\bDireito\b/gi,'Dir.')
      .replace(/\bAdministrativo\b/gi,'Admin.')
      .replace(/\bAdministração\b/gi,'Adm.')
      .replace(/\bConstitucional\b/gi,'Const.')
      .replace(/\bRegimento Interno\b/gi,'Reg. Interno')
      .replace(/\bReconhecimento\b/gi,'Reconh.')
      .replace(/\bAprendizado de Máquina\b/gi,'Aprend. de Máquina')
      .replace(/\bNoções de\b/gi,'Noções de');
    return p;
  }).flatMap((parte,i,partes)=>{
    const out=[];let atual='';
    for(const palavra of parte.split(/\s+/)){
      if(atual && (atual+' '+palavra).length>limite){out.push(atual);atual=palavra;}
      else atual+=(atual?' ':'')+palavra;
    }
    if(atual)out.push(atual);
    // A barra encerra a parte anterior à conjunção; quebras por largura não recebem barra.
    if(i<partes.length-1&&out.length)out[out.length-1]+=' /';
    return out;
  });
}

export function montar(ctx) {
  const svg = $('metro');
  const abrir = e => {
    const g = e.target.closest('.dt-estacao[data-disciplina]');
    if (!g) return;
    ctx.abrirDisciplina(Number(g.dataset.disciplina));
  };
  svg.addEventListener('click', abrir);
  svg.addEventListener('keydown', e => { if (e.key === 'Enter' || e.key === ' ') { if (!e.target.closest('.dt-estacao')) return; e.preventDefault(); abrir(e); } });
  // Observar a janela de rolagem, não o SVG que cresce com o número de disciplinas.
  new ResizeObserver(() => desenhar(ctx)).observe($('dtMapScroll'));
  if (document.fonts?.ready) document.fonts.ready.then(() => desenhar(ctx));
}

export function desenhar(ctx) {
  const svg = $('metro'), fig = $('fig'), janela = $('dtMapScroll');
  const disponivel = janela.clientWidth;
  if (!disponivel || fig.hidden) return;
  const disc = ctx.S.disc, n = disc.length;
  if (!n) { svg.replaceChildren(); fig.style.width = ''; fig.style.height = ''; return; }
  const mobile=window.matchMedia('(max-width: 780px)').matches;
  const R=mobile?13:24, Y=mobile?24:34, PASSO=mobile?40:74;
  const anel=mobile?3.5:6, trilho=mobile?4:8, valorTam=mobile?10:14;
  const TAM=mobile?9:disponivel<500?10:11, entre=TAM+(mobile?1:3);
  const medida = document.createElement('canvas').getContext('2d');
  if (medida) medida.font = '600 '+TAM+'px Figtree, system-ui, sans-serif';
  const nomes = disc.map(d => String(d.nome || 'Disciplina'));
  const rotulos = nomes.map(nome=>linhasRotulo(nome,mobile?18:25));
  const medir = s => Math.ceil((medida ? medida.measureText(s).width : s.length*TAM)*1.12);
  const larguras=rotulos.map(ls=>Math.max(...ls.map(medir)));
  const linhas=Math.max(...rotulos.map(ls=>ls.length));
  // No celular, o espaço extra de um rótulo longo afeta somente a próxima estação.
  // A projeção perpendicular à diagonal protege os textos de sobreposição.
  const passoMin=Math.max(PASSO,Math.ceil((linhas*entre+TAM)*Math.SQRT2+12));
  const offsets=[0];
  for(let i=1;i<n;i++){
    const gap=mobile?Math.max(PASSO,Math.ceil(((rotulos[i-1].length-1)*entre+TAM+3)*Math.SQRT2)):passoMin;
    offsets.push(offsets[i-1]+gap);
  }
  const margem=mobile?5:12, fim=offsets[n-1];
  const esquerda=Math.ceil(Math.max(mobile?20:R+12,...larguras.map((w,i)=>w*PROJ-offsets[i]+margem)));
  const direita=mobile?Math.ceil(Math.max(20,...rotulos.map((ls,i)=>(ls.length-1)*entre*PROJ+TAM+margem-(fim-offsets[i])))):Math.ceil(Math.max(R+12,(linhas-1)*entre*PROJ+TAM+12));
  const natural=esquerda+direita+fim;
  const largura=Math.max(disponivel,natural);
  const sobra=largura-natural;
  const x0=mobile?esquerda+sobra/2:n>1?esquerda:Math.max(esquerda,Math.min(largura-direita,Math.floor(largura/2)));
  const passo=n>1&&!mobile?sobra/(n-1):0;
  const yNome=Y+R+(mobile?10:17);
  const altura=Math.ceil(yNome+Math.max(...rotulos.map((ls,i)=>(larguras[i]+(ls.length-1)*entre)*PROJ))+TAM+(mobile?6:10));
  fig.style.width = largura+'px';
  fig.style.height = altura+'px';
  svg.setAttribute('viewBox', '0 0 '+largura+' '+altura);
  svg.style.color = 'var(--ink)';
  const tops = ctx.topicos();
  const x = i => x0+offsets[i]+i*passo;
  let s = '';
  for(let i=0;i<n-1;i++) s += '<line x1="'+x(i)+'" y1="'+Y+'" x2="'+x(i+1)+'" y2="'+Y+'" stroke="'+cor(i)+'" stroke-width="'+trilho+'" stroke-linecap="round"/>';
  disc.forEach((d,i) => {
    const cx=x(i), m=dominioMedido(ctx.S,tops,d), valor=m==null?'–':pct(m);
    const descricao=nomes[i]+': '+(m==null?'ainda sem respostas':valor+' de domínio medido');
    s += '<g class="dt-estacao" role="button" tabindex="0" data-disciplina="'+i+'" aria-label="'+esc(descricao+' — abrir disciplina')+'"><title>'+esc(descricao+' — abrir disciplina')+'</title>'
      + (mobile?'<rect x="'+(cx-20)+'" y="'+(Y-22)+'" width="40" height="44" fill="transparent" pointer-events="all"/>':'')
      + '<circle cx="'+cx+'" cy="'+Y+'" r="'+R+'" fill="var(--bg)" stroke="'+cor(i)+'" stroke-width="'+anel+'"/>'
      + '<text class="dt-estacao-valor" x="'+cx+'" y="'+Y+'" text-anchor="middle" dominant-baseline="central" font-family="Figtree, sans-serif" font-weight="800" font-size="'+valorTam+'" fill="currentColor">'+valor+'</text>'
      + '<line x1="'+cx+'" y1="'+(Y+R+3)+'" x2="'+cx+'" y2="'+(yNome-6)+'" stroke="currentColor" stroke-opacity=".4" stroke-width="1.5"/>'
      + '<text class="dt-estacao-nome" x="'+cx+'" y="'+yNome+'" transform="rotate(-'+ANGULO+' '+cx+' '+yNome+')" text-anchor="end" dominant-baseline="central" font-family="Figtree, sans-serif" font-weight="600" font-size="'+TAM+'" fill="var(--mute)">'+rotulos[i].map((l,j)=>'<tspan x="'+cx+'" dy="'+(j?entre:0)+'">'+esc(l)+'</tspan>').join('')+'</text></g>';
  });
  svg.innerHTML = s;
}
