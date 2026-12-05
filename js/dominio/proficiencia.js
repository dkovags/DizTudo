// Domínio por tópico a partir das respostas, e lacunas.

export const LIMIAR_LACUNA = 0.55;
export const MIN_RESPOSTAS_LACUNA = 2;
const PASSO = 0.25;

// Valor da resposta: acerto 1, erro 0, em branco 0,4.
export function valorResposta(resp, gabarito) {
  if (resp === 'branco') return 0.4;
  return resp === gabarito ? 1 : 0;
}

// Atualiza o domínio do tópico (média móvel exponencial).
export function registrarResposta(S, id, dominioAtual, resp, gabarito) {
  const P = S.prof[id] || (S.prof[id] = { p: dominioAtual, n: 0, ok: 0, erros: {} });
  const r = valorResposta(resp, gabarito);
  P.p = Math.min(0.98, Math.max(0.02, P.p + PASSO * (r - P.p)));
  P.n++;
  if (r === 1) P.ok++;
  return P;
}

// Troca a classificação do erro de uma resposta.
export function classificarErro(S, id, anterior, novo) {
  const P = S.prof[id];
  if (!P) return;
  if (anterior) P.erros[anterior] = Math.max(0, (P.erros[anterior] || 1) - 1);
  P.erros[novo] = (P.erros[novo] || 0) + 1;
}

export function erroMaisComum(P) {
  const e = Object.entries((P && P.erros) || {}).sort((a, b) => b[1] - a[1])[0];
  return e && e[1] ? e[0] : null;
}

export function avaliados(S, tops) {
  return tops.filter(t => S.prof[t.id]);
}

export function listarLacunas(S, tops) {
  return avaliados(S, tops)
    .filter(t => S.prof[t.id].n >= MIN_RESPOSTAS_LACUNA && t.p < LIMIAR_LACUNA)
    .sort((a, b) => a.p - b.p);
}

// Domínio médio medido de uma disciplina (null se ainda sem respostas).
export function dominioMedido(S, tops, d) {
  const ts = tops.filter(t => t.d === d && S.prof[t.id] && S.prof[t.id].n > 0);
  return ts.length ? ts.reduce((a, t) => a + t.p, 0) / ts.length : null;
}
