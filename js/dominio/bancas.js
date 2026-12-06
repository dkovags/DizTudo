// Perfil das bancas: formato das questões e estilo de cobrança.

export const BANCAS = {
  cebraspe: { nome: 'Cebraspe', tipo: 'CE', estilo: 'itens de julgamento Certo/Errado; um item errado anula um certo; afirmações que trocam detalhes (prazos, exceções, competências, quóruns); cobra letra da lei e jurisprudência do STF e do STJ' },
  fgv: { nome: 'FGV', tipo: 'ME', estilo: 'múltipla escolha com 5 alternativas (A a E); enunciados longos com casos concretos; cobra aplicação prática e jurisprudência' },
  fcc: { nome: 'FCC', tipo: 'ME', estilo: 'múltipla escolha com 5 alternativas (A a E); forte cobrança da literalidade da lei; enunciados objetivos' },
  vunesp: { nome: 'Vunesp', tipo: 'ME', estilo: 'múltipla escolha com 5 alternativas (A a E); enunciados diretos; literalidade e conceitos' },
  cesgranrio: { nome: 'Cesgranrio', tipo: 'ME', estilo: 'múltipla escolha com 5 alternativas (A a E); enunciados objetivos com situações práticas' },
  quadrix: { nome: 'Quadrix', tipo: 'ME', estilo: 'múltipla escolha com 5 alternativas (A a E) na maioria dos concursos (alguns usam itens Certo/Errado); muitos conselhos profissionais; cobra legislação do órgão e literalidade' },
  ibfc: { nome: 'IBFC', tipo: 'ME', estilo: 'múltipla escolha com 4 ou 5 alternativas; enunciados curtos e diretos; literalidade da lei e conceitos' },
  funrio: { nome: 'Funrio', tipo: 'ME', estilo: 'múltipla escolha com 5 alternativas (A a E); enunciados objetivos; literalidade da lei' },
  consulplan: { nome: 'Consulplan', tipo: 'ME', estilo: 'múltipla escolha com 4 ou 5 alternativas; textos longos em português; literalidade da lei e situações práticas' },
  iades: { nome: 'IADES', tipo: 'ME', estilo: 'múltipla escolha com 5 alternativas (A a E); muitos concursos do Distrito Federal e de conselhos; literalidade da lei e situações práticas' },
  aocp: { nome: 'AOCP', tipo: 'ME', estilo: 'múltipla escolha com 5 alternativas (A a E); enunciados objetivos; literalidade da lei e conceitos' },
  idecan: { nome: 'Idecan', tipo: 'ME', estilo: 'múltipla escolha com 4 ou 5 alternativas; enunciados diretos; literalidade da lei' },
  ibgp: { nome: 'IBGP', tipo: 'ME', estilo: 'múltipla escolha com 4 ou 5 alternativas; muitos concursos municipais de Minas Gerais; literalidade da lei e conceitos' },
  fundatec: { nome: 'Fundatec', tipo: 'ME', estilo: 'múltipla escolha com 5 alternativas (A a E); muitos concursos do Rio Grande do Sul; literalidade da lei e interpretação de textos' },
  ufg: { nome: 'UFG', tipo: 'ME', estilo: 'Centro de Seleção da UFG: múltipla escolha com 4 ou 5 alternativas; muitos concursos de Goiás; literalidade da lei e situações práticas' },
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
