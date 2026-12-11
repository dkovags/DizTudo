// Forma do estado do candidato e migrações de versões anteriores.
import { EXEMPLO } from './catalogo.js';

export function estadoPadrao() {
  return {
    cargo: '', banca: 'cebraspe', prova: '', prog: '', disc: [],
    horas: [4, 2, 2, 2, 2, 2, 4],   // Dom..Sáb
    horasDia: {},                    // exceções por data "AAAA-MM-DD" -> horas
    prof: {}, done: {}, estudos: {},
    materiais: [], aulaFeita: {},
    agenda: {},                      // dias fixos do plano: "AAAA-MM-DD" -> { blocos, parcial? }
    remanejados: {},                 // blocos atrasados já redistribuídos ou descartados
    planoExcluidos: {},              // conteúdos retirados do plano por concurso/cargo
    fila: [],                        // atrasados esperando encaixe
    foco: 'fraco', link: '', cargoAlvo: '',
    alvo: null,                      // concurso escolhido no acervo: { modo: 'abertos'|'realizados', banca, codigo, nome, dias? }
  };
}

// Completa campos que faltam e remove o edital de exemplo usado como ponto de partida.
// Devolve { S, mudou }.
export function normalizarEstado(dados) {
  let S = dados && dados.disc ? dados : estadoPadrao();
  let mudou = false;
  const base = estadoPadrao();
  for (const k of Object.keys(base)) if (S[k] === undefined) { S[k] = base[k]; mudou = true; }
  if (S.prog === EXEMPLO || (!(S.disc || []).length && /\(exemplo\)$/.test(S.cargo || ''))) {
    Object.assign(S, { prog: '', disc: [], cargo: '', prova: '', prof: {}, done: {}, estudos: {} });
    mudou = true;
  }
  return { S, mudou };
}
