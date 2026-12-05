// Edital: leitura do conteúdo programático no formato
//   Disciplina | nº de questões: tópico; tópico*; ...
// O asterisco marca alta incidência na banca.

// Normaliza texto para comparação (minúsculas, sem acentos).
export function nrm(x) {
  return String(x || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '');
}

// Identificador estável de um tópico.
export const tid = (d, t) => d.nome + '::' + t.nome;

const LINHA = /^(.+?)\s*\|\s*(\d+)\s*:\s*(.+)$/;

// Converte o texto em disciplinas. Preserva autoavaliação e material de
// disciplinas que já existiam com o mesmo nome.
export function parseEdital(txt, anteriores = []) {
  const out = [];
  String(txt || '').split('\n').forEach(l => {
    const m = l.match(LINHA);
    if (!m) return;
    const nome = m[1].trim();
    const old = anteriores.find(d => d.nome === nome);
    out.push({
      nome,
      q: +m[2],
      auto: old ? old.auto : 2,
      material: old ? old.material : true,
      top: m[3].split(';').map(t => t.trim()).filter(Boolean).map(t => ({
        nome: t.replace(/\*$/, '').trim(),
        inc: /\*$/.test(t) ? 1.5 : 1,
      })),
    });
  });
  return out;
}

export function contarTopicos(disc) {
  return disc.reduce((a, d) => a + d.top.length, 0);
}

// Busca no catálogo: todas as palavras precisam aparecer em órgão, cargo ou banca.
export function buscarEditais(catalogo, bancas, consulta) {
  const q = nrm(consulta).trim();
  return catalogo.filter(e => !q || q.split(/\s+/).every(w => nrm(e.orgao + ' ' + e.cargo + ' ' + bancas[e.banca].nome).includes(w)));
}
