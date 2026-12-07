// A navegação usa o conceito canônico; a disciplina de exibição não altera a classificação.
export function chaveConceito(item) {
  return `${item.disciplina_canonica}:${item.assunto_canonico}`;
}
export function filtroConceito(catalogo, disciplina, chave) {
  if (!chave) return { disciplina, assunto: '' };
  if (!catalogo) return { disciplina, assunto: chave };
  const item = (catalogo.assuntos || []).find(x => x.disciplina_exibicao === disciplina && chaveConceito(x) === chave);
  if (!item) throw new Error('Assunto não encontrado na disciplina selecionada.');
  return { disciplina: item.disciplina_canonica, assunto: item.assunto_canonico };
}
