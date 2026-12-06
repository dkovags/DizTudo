// Incidência de disciplinas e assuntos numa banca, a partir da resposta de /acervo/incidencia.
// Sem disciplina escolhida: soma por disciplina. Com disciplina: lista os assuntos dela.

export const AMOSTRA_MINIMA = 30;   // cadernos; abaixo disso, a tela avisa que a amostra é pequena

export function resumirIncidencia(r, disciplina = '') {
  const linhas = (r && r.linhas) || [];
  const comAssuntos = new Set((r && r.comAssuntos) || []);
  const grupos = new Map();
  for (const l of linhas) {
    const codigo = disciplina ? (l.assunto || '') : l.disciplina;
    const nome = disciplina ? (l.nomeAssunto || 'Sem assunto identificado') : l.nomeDisciplina;
    const g = grupos.get(codigo) || { codigo, nome, n: 0, temAssuntos: comAssuntos.has(l.disciplina) };
    g.n += l.n;
    grupos.set(codigo, g);
  }
  const total = [...grupos.values()].reduce((s, g) => s + g.n, 0);
  const itens = [...grupos.values()].sort((a, b) => b.n - a.n || a.nome.localeCompare(b.nome)).map(g => ({ ...g, frac: total ? g.n / total : 0 }));
  const [de, ate] = (r && r.anos) || [null, null];
  return {
    questoes: (r && r.questoes) || 0, cadernos: (r && r.cadernos) || 0, concursos: (r && r.concursos) || 0,
    anos: de && ate ? (de === ate ? String(de) : `${de} a ${ate}`) : '',
    amostraPequena: ((r && r.cadernos) || 0) < AMOSTRA_MINIMA,
    temAssuntos: disciplina ? comAssuntos.has(disciplina) : false,
    maior: itens.length ? itens[0].frac : 1,
    itens,
  };
}
