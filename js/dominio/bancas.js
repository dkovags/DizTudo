// Perfil das bancas: formato das questões e estilo de cobrança.

export const BANCAS = {
  cebraspe: { nome: 'Cebraspe', tipo: 'CE', estilo: 'itens de julgamento Certo/Errado; um item errado anula um certo; afirmações que trocam detalhes (prazos, exceções, competências, quóruns); cobra letra da lei e jurisprudência do STF e do STJ' },
  fgv: { nome: 'FGV', tipo: 'ME', estilo: 'múltipla escolha com 5 alternativas (A a E); enunciados longos com casos concretos; cobra aplicação prática e jurisprudência' },
  fcc: { nome: 'FCC', tipo: 'ME', estilo: 'múltipla escolha com 5 alternativas (A a E); forte cobrança da literalidade da lei; enunciados objetivos' },
  vunesp: { nome: 'Vunesp', tipo: 'ME', estilo: 'múltipla escolha com 5 alternativas (A a E); enunciados diretos; literalidade e conceitos' },
  cesgranrio: { nome: 'Cesgranrio', tipo: 'ME', estilo: 'múltipla escolha com 5 alternativas (A a E); enunciados objetivos com situações práticas' },
};

// Tipos de erro que o candidato informa ao errar uma questão.
export const ERROS = {
  conteudo: 'Lacuna de conteúdo',
  interp: 'Interpretação',
  pegadinha: 'Pegadinha da banca',
  desatencao: 'Desatenção / chute',
};

export function gabaritosValidos(tipo) {
  return tipo === 'CE' ? ['C', 'E'] : ['A', 'B', 'C', 'D', 'E'];
}
