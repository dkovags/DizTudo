// Mapa de metrô: estações coloridas, percentual medido no centro e nome completo na diagonal.
import { $, esc, pct, cor } from './util.js';
import { dominioMedido } from '../dominio/proficiencia.js';

const R = 24, Y = 34, PASSO = 74, TAM = 13, ANGULO = 45;
const PROJ = Math.SQRT1_2;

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
  const medida = document.createElement('canvas').getContext('2d');
  if (medida) medida.font = '600 '+TAM+'px Figtree, system-ui, sans-serif';
  const nomes = disc.map(d => String(d.nome || 'Disciplina'));
  const larguras = nomes.map(nome => Math.ceil((medida ? medida.measureText(nome).width : nome.length*TAM) * 1.12));
  // O texto sobe da esquerda para a direita; reservar sua projeção à esquerda e abaixo.
  const esquerda = Math.ceil(Math.max(R+12, ...larguras.map((w,i) => w*PROJ-i*PASSO+16)));
  const direita = R+18;
  const largura = Math.max(disponivel, esquerda+direita+(n-1)*PASSO);
  const passo = n>1 ? (largura-esquerda-direita)/(n-1) : 0;
  const x0 = n>1 ? esquerda : Math.max(esquerda, Math.floor(largura/2));
  const yNome = Y+R+20;
  const altura = Math.ceil(yNome+Math.max(...larguras)*PROJ+24);
  fig.style.width = largura+'px';
  fig.style.height = altura+'px';
  svg.setAttribute('viewBox', '0 0 '+largura+' '+altura);
  svg.style.color = 'var(--ink)';
  const tops = ctx.topicos();
  const x = i => x0+i*passo;
  let s = '';
  for(let i=0;i<n-1;i++) s += '<line x1="'+x(i)+'" y1="'+Y+'" x2="'+x(i+1)+'" y2="'+Y+'" stroke="'+cor(i)+'" stroke-width="8" stroke-linecap="round"/>';
  disc.forEach((d,i) => {
    const cx=x(i), m=dominioMedido(ctx.S,tops,d), valor=m==null?'–':pct(m);
    const descricao=nomes[i]+': '+(m==null?'ainda sem respostas':valor+' de domínio medido');
    s += '<g class="dt-estacao" role="button" tabindex="0" data-disciplina="'+i+'" aria-label="'+esc(descricao+' — abrir disciplina')+'"><title>'+esc(descricao+' — abrir disciplina')+'</title>'
      + '<circle cx="'+cx+'" cy="'+Y+'" r="'+R+'" fill="var(--bg)" stroke="'+cor(i)+'" stroke-width="6"/>'
      + '<text class="dt-estacao-valor" x="'+cx+'" y="'+Y+'" text-anchor="middle" dominant-baseline="central" font-family="Figtree, sans-serif" font-weight="800" font-size="14" fill="currentColor">'+valor+'</text>'
      + '<line x1="'+cx+'" y1="'+(Y+R+3)+'" x2="'+cx+'" y2="'+(yNome-6)+'" stroke="currentColor" stroke-opacity=".4" stroke-width="1.5"/>'
      + '<text class="dt-estacao-nome" x="'+cx+'" y="'+yNome+'" transform="rotate(-'+ANGULO+' '+cx+' '+yNome+')" text-anchor="end" dominant-baseline="central" font-family="Figtree, sans-serif" font-weight="600" font-size="'+TAM+'" fill="var(--mute)">'+esc(nomes[i])+'</text></g>';
  });
  svg.innerHTML = s;
}
