// Concurso-alvo escolhido no acervo. Dois modos:
// – abertos: a prova ainda não foi aplicada; o plano vai até a data da prova (do edital ou informada pelo candidato);
// – realizados: o concurso já teve prova; o candidato escolhe por quantos dias quer estudar mirando o próximo,
//   e o plano vai até hoje + esses dias (a "data-alvo").
import { ds, somarDias } from './datas.js';

export const MODOS = { abertos: 'Prova marcada', realizados: 'Prazo definido por você' };
export const DIAS_PADRAO = 180;
export const DIAS_MIN = 7;
export const DIAS_MAX = 1095;

const FASES = {
  'inscricoes-abertas': 'inscrições abertas', 'Inscrições abertas': 'inscrições abertas',
  'em-andamento': 'em andamento', 'Em andamento': 'em andamento',
  novos: 'em breve', Previsto: 'previsto', encerrado: 'encerrado', Realizado: 'realizado',
};

// Prazo de estudo em dias, dentro dos limites (texto ou número; vazio = padrão).
export function normalizarDias(v) {
  const n = Math.round(Number(String(v ?? '').replace(',', '.')));
  if (!Number.isFinite(n) || n <= 0) return DIAS_PADRAO;
  return Math.min(DIAS_MAX, Math.max(DIAS_MIN, n));
}

// Data-alvo "AAAA-MM-DD" a partir de hoje (Date) e do prazo em dias.
export function dataAlvo(hoje, dias) {
  return ds(somarDias(hoje, normalizarDias(dias)));
}

export function textoFase(fase) {
  return FASES[fase] || (fase ? String(fase) : '');
}

// Campos do estado ao escolher um concurso do acervo. O cargo preferido é o filtro digitado; se não houver,
// o primeiro cargo da prova (realizados) ou nenhum.
// Devolve { alvo, cargo, cargoAlvo, banca?, prova? } para mesclar em S.
export function escolherConcurso(c, modo, { hoje, dias, cargoFiltro = '', bancas = {} }) {
  const cargoAlvo = String(cargoFiltro || '').trim() || (c.cargos && c.cargos[0]) || '';
  const r = {
    alvo: { modo, banca: c.banca, codigo: c.codigo, nome: c.nome, ano: c.ano ?? null, edital: c.edital ?? null, editalUrl: c.editalUrl ?? null },
    cargo: [c.nome, cargoAlvo].filter(Boolean).join(' – ').slice(0, 300),
    cargoAlvo: cargoAlvo.slice(0, 300),
  };
  if (bancas[c.banca]) r.banca = c.banca;
  if (modo === 'realizados') {
    r.alvo.dias = normalizarDias(dias);
    r.prova = dataAlvo(hoje, r.alvo.dias);
  }
  return r;
}

// Recalcula a data-alvo quando o candidato muda o prazo (só no modo realizados).
export function mudarPrazo(alvo, hoje, dias) {
  if (!alvo || alvo.modo !== 'realizados') return null;
  const d = normalizarDias(dias);
  return { alvo: { ...alvo, dias: d }, prova: dataAlvo(hoje, d) };
}
