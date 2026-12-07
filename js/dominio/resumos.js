// Recortes do acervo a partir de /acervo/resumo/{orgaos|cargos|editais}: transforma a resposta em linhas de tabela.
// Funções puras (sem DOM), testadas em tests/dominio.test.mjs.

export const BLOCOS = { basicos: 'Básicos', especificos: 'Específicos', especializados: 'Especializados', complementares: 'Complementares' };
const SEM_DISCIPLINA = 'Fora da lista de disciplinas';

function periodo(anos) {
  const [de, ate] = anos || [null, null];
  return de && ate ? (de === ate ? String(de) : `${de} a ${ate}`) : '';
}

// Lista para escolher (órgãos ou cargos): nome, total de questões, concursos e período.
export function listaRecorte(r, tipo) {
  return ((r && r.lista) || []).map(l => ({
    chave: tipo === 'orgaos' ? String(l.id) : l.chave,
    nome: tipo === 'orgaos' ? (l.sigla && !l.nome.includes(l.sigla) ? `${l.nome} (${l.sigla})` : l.nome) + (l.uf ? ` – ${l.uf}` : '') : l.nome,
    questoes: l.questoes || 0, concursos: l.concursos || 0, periodo: periodo(l.anos),
  }));
}

// Incidência de um órgão ou cargo: soma por disciplina; com disciplina escolhida, por assunto.
export function incidenciaRecorte(r, disciplina = '') {
  const grupos = new Map();
  for (const l of (r && r.linhas) || []) {
    if (disciplina && l.disciplina !== disciplina) continue;
    const codigo = disciplina ? (l.assunto || '') : l.disciplina;
    const nome = disciplina ? (l.nomeAssunto || 'Sem assunto identificado') : (l.nomeDisciplina || l.disciplina || SEM_DISCIPLINA);
    const g = grupos.get(codigo) || { codigo, nome, n: 0 };
    g.n += l.n || 0;
    grupos.set(codigo, g);
  }
  const total = [...grupos.values()].reduce((s, g) => s + g.n, 0);
  const itens = [...grupos.values()].sort((a, b) => b.n - a.n || a.nome.localeCompare(b.nome)).map(g => ({ ...g, frac: total ? g.n / total : 0 }));
  return { total, concursos: (r && r.concursos) || 0, periodo: periodo(r && r.anos), itens, maior: itens.length ? itens[0].frac : 1 };
}

// O que os editais pedem: sem disciplina, uma linha por disciplina e bloco (em quantos cargos aparece);
// com disciplina, os assuntos dela.
export function pedidosEditais(r) {
  const cargos = (r && r.cargos) || 0;
  const itens = ((r && r.linhas) || []).map(l => r.disciplina
    ? { codigo: l.assunto || '', nome: l.nomeAssunto || 'Tópicos sem assunto da lista', cargos: l.cargos || 0, editais: l.editais || 0, topicos: l.topicos || 0 }
    : { codigo: l.disciplina || '', nome: l.nomeDisciplina || SEM_DISCIPLINA, bloco: BLOCOS[l.bloco] || '', cargos: l.cargos || 0, editais: l.editais || 0,
        questoesMedia: l.questoesMedia, temDisciplina: !!l.disciplina });
  return { editais: (r && r.editais) || 0, concursos: (r && r.concursos) || 0, cargos,
    itens: itens.map(i => ({ ...i, frac: cargos ? Math.min(1, i.cargos / cargos) : 0 })) };
}
