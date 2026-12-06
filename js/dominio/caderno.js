// Caderno com questões reais do acervo: converte as questões da API para o formato da aba Questões e liga cada uma
// ao tópico do edital mais parecido com o assunto dela (para o desempenho alimentar o plano).
import { similaridade } from './provas.js';

// Tópico do edital mais parecido com o assunto (palavras em comum); sem nenhuma, o tópico escolhido na tela.
export function topicoDoAssunto(nomeAssunto, topicos, padrao) {
  let melhor = null, nota = 0;
  for (const t of topicos) {
    const n = similaridade(nomeAssunto || '', t.t.nome) + similaridade(nomeAssunto || '', t.d.nome) * 0.1;
    if (n > nota) { nota = n; melhor = t.id; }
  }
  return nota >= 1 ? melhor : padrao;
}

export function questoesDoCaderno(lista, topicos, padrao) {
  return (lista || []).map(q => {
    const vezes = q.vezes > 1 ? ` · cobrada em ${q.vezes} concursos${q.outras ? ' (também: ' + q.outras + ')' : ''}` : '';
    const base = [q.base, q.contexto].filter(Boolean).join('\n\n');
    return {
      tipo: q.tipo, enunciado: q.enunciado, alternativas: q.alternativas || [], gabarito: q.gabarito, base,
      real: true, assunto: q.nomeAssunto || '',
      origem: `${q.concurso}${q.ano ? ' ' + q.ano : ''}${q.nomeAssunto ? ' · ' + q.nomeAssunto : ''}${vezes}`,
      top: topicoDoAssunto(q.nomeAssunto, topicos, padrao),
    };
  });
}
