// Testes da camada de domínio. Rodar com: node --test diztudo/tests/
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { parseEdital, buscarEditais, tid } from '../js/dominio/edital.js';
import { listarTopicos, dominioInicial, calcularPrioridade } from '../js/dominio/prioridade.js';
import { gerarPlano, TIPOS, congelar, listarAtrasados, redistribuirAtrasados, descartarAtrasados, liberarFuturo } from '../js/dominio/plano.js';
import { registrarResposta, listarLacunas } from '../js/dominio/proficiencia.js';
import { lerIndice, sugerirTopicos, proxAula } from '../js/dominio/material.js';
import { parseGabarito, ehGabarito, incidencia, parear, itensReais } from '../js/dominio/provas.js';
import { ds, somarDias } from '../js/dominio/datas.js';
import { BANCAS } from '../js/dominio/bancas.js';
import { EDITAIS } from '../js/dados/catalogo.js';
import { estadoPadrao, normalizarEstado } from '../js/dados/estado.js';

const EDITAL = `Português | 20: Interpretação*; Crase
Direito Administrativo | 10: Atos administrativos*; Processo administrativo (Lei 9.784/1999); Licitações`;

function estado(extra = {}) {
  const S = { ...estadoPadrao(), ...extra };
  S.disc = parseEdital(EDITAL);
  return S;
}
const H0 = new Date(2026, 11, 7); // segunda, 7/12/2026

test('edital: lê disciplinas, peso e incidência', () => {
  const d = parseEdital(EDITAL);
  assert.equal(d.length, 2);
  assert.equal(d[0].q, 20);
  assert.deepEqual(d[0].top.map(t => [t.nome, t.inc]), [['Interpretação', 1.5], ['Crase', 1]]);
  assert.equal(parseEdital('linha sem formato').length, 0);
});

test('edital: preserva autoavaliação ao reaplicar', () => {
  const d = parseEdital(EDITAL);
  d[1].auto = 5;
  assert.equal(parseEdital(EDITAL, d)[1].auto, 5);
});

test('catálogo: busca por palavras e 12 editais da Câmara', () => {
  assert.equal(buscarEditais(EDITAIS, BANCAS, 'camara').length, 12);
  assert.equal(buscarEditais(EDITAIS, BANCAS, 'camara jornalismo').length, 1);
  for (const e of EDITAIS) assert.ok(parseEdital(e.prog).length >= 5, e.id);
});

test('prioridade: no foco "o que sei menos", tópico fraco sobe', () => {
  const S = estado();
  S.disc[0].auto = 5; S.disc[1].auto = 1;
  const tops = listarTopicos(S, null).sort((a, b) => b.prio - a.prio);
  assert.equal(tops[0].d.nome, 'Direito Administrativo');
  assert.ok(calcularPrioridade('cai', 10, 1, 0.8, 1) > calcularPrioridade('fraco', 10, 1, 0.8, 1));
  assert.equal(dominioInicial(1), 0.15);
});

test('plano: vai até a prova, respeita horas e exceções', () => {
  const S = estado({ prova: ds(somarDias(H0, 20)), horas: [2, 2, 2, 2, 2, 2, 2] });
  S.horasDia[ds(somarDias(H0, 2))] = 0;
  const P = gerarPlano(S, listarTopicos(S, null), H0);
  assert.equal(P.dias.length, 21);
  assert.equal(P.semanas, 3);
  assert.equal(P.dias[2].blocos.length, 0);
  assert.ok(P.dias[2].esp);
  assert.ok(P.dias[20].prova);
  assert.equal(P.dias[0].blocos.reduce((a, b) => a + b.dur, 0), 120);
});

test('plano: véspera só tem revisão, até 3 h', () => {
  const S = estado({ prova: ds(somarDias(H0, 10)), horas: [6, 6, 6, 6, 6, 6, 6] });
  const P = gerarPlano(S, listarTopicos(S, null), H0);
  const v = P.dias[9];
  assert.ok(v.vespera);
  assert.ok(v.blocos.length > 0);
  assert.ok(v.blocos.every(b => b.tipo === TIPOS.vespera));
  assert.ok(v.blocos.reduce((a, b) => a + b.dur, 0) <= 180);
  assert.ok(!P.dias[8].vespera);
});

test('plano: revisões em 1 dia após estudo previsto', () => {
  const S = estado({ prova: ds(somarDias(H0, 40)) });
  const P = gerarPlano(S, listarTopicos(S, null), H0);
  assert.ok(P.dias[1].blocos.some(b => b.tipo === TIPOS.revisao));
});

test('proficiência: acerto sobe, erro desce, lacuna aparece', () => {
  const S = estado();
  const id = tid(S.disc[1], S.disc[1].top[0]);
  registrarResposta(S, id, 0.3, 'E', 'C');
  registrarResposta(S, id, S.prof[id].p, 'E', 'C');
  assert.ok(S.prof[id].p < 0.3);
  assert.equal(S.prof[id].n, 2);
  assert.equal(listarLacunas(S, listarTopicos(S, null))[0].id, id);
  registrarResposta(S, id, S.prof[id].p, 'C', 'C');
  assert.equal(S.prof[id].ok, 1);
});

test('material: lê índice, descarta lixo e associa aulas', () => {
  let n = 0;
  const aulas = lerIndice('Aula 00 – Atos administrativos\nBaixar PDF\n100%\nAula 01 – Processo administrativo federal https://x.y/1', '', () => 'a' + n++);
  assert.equal(aulas.length, 2);
  assert.equal(aulas[1].link, 'https://x.y/1');
  const S = estado();
  const tops = listarTopicos(S, null);
  const ato = sugerirTopicos(aulas[0].titulo, tops, 'Direito Administrativo');
  assert.deepEqual(ato, ['Direito Administrativo::Atos administrativos']);
  S.materiais = [{ id: 'm', aulas: [{ id: 'x', titulo: 'A', tops: ato }, { id: 'y', titulo: 'B', tops: ato }] }];
  S.aulaFeita = { x: 1 };
  assert.equal(proxAula(S, ato[0]).id, 'y');
});

test('provas: gabarito, incidência, pareamento e itens reais', () => {
  const gab = 'GABARITO DEFINITIVO\n' + Array.from({ length: 3 }, (_, k) => `Item ${[1, 2, 3, 4, 5, 6, 7, 8, 9, 10].map(x => x + 10 * k).join(' ')} Gabarito C E C E X C E C E C`).join('\n');
  assert.ok(ehGabarito(gab));
  const r = parseGabarito(gab);
  assert.equal(r[1], 'C'); assert.equal(r[2], 'E'); assert.equal(r[5], 'X'); assert.equal(Object.keys(r).length, 30);
  const id = 'Direito Administrativo::Atos administrativos';
  const P = [
    { id: 'p', tipo: 'prova', cargo: 'Analista Legislativo', orgao: 'Câmara', ano: '2026', bases: {}, gab: null, itens: Array.from({ length: 30 }, (_, i) => ({ n: i + 1, texto: 'item ' + (i + 1), base: '', top: id })) },
    { id: 'g', tipo: 'gab', nome: 'gabarito.pdf', cargo: 'Analista Legislativo', resp: r },
  ];
  assert.equal(incidencia(P).tot, 30);
  parear(P);
  assert.equal(P[0].gab, 'g');
  const re = itensReais(P, id);
  assert.equal(re.length, 27); // 3 anulados
  assert.ok(re.every(q => q.gabarito === 'C' || q.gabarito === 'E'));
});

test('estado: completa campos e remove o exemplo como ponto de partida', () => {
  const { S, mudou } = normalizarEstado({ disc: [], cargo: 'Analista Judiciário – Área Judiciária (exemplo)', horas: [1, 1, 1, 1, 1, 1, 1], prof: {} });
  assert.ok(mudou);
  assert.equal(S.cargo, '');
  assert.deepEqual(S.horasDia, {});
  assert.deepEqual(S.horas, [1, 1, 1, 1, 1, 1, 1]);
});

// ---- semana fixa e atrasados ----
function planoFixo(S, h0) {
  const P = gerarPlano(S, listarTopicos(S, null), h0, { atrasados: S.fila });
  congelar(S, P, h0);
  return P;
}

test('semana fixa: os próximos 7 dias não mudam quando o domínio muda', () => {
  const S = estado({ prova: ds(somarDias(H0, 30)) });
  const antes = planoFixo(S, H0).dias.slice(0, 7).map(d => d.blocos.map(b => b.t.id).join());
  S.disc[0].auto = 5; // muda prioridades
  S.prof[tid(S.disc[1], S.disc[1].top[0])] = { p: 0.95, n: 5, ok: 5, erros: {} };
  const P = planoFixo(S, H0);
  assert.deepEqual(P.dias.slice(0, 7).map(d => d.blocos.map(b => b.t.id).join()), antes);
  assert.ok(P.dias[7].previsao && !P.dias[6].previsao);
});

test('atrasados: blocos não feitos de ontem aparecem; feitos não', () => {
  const S = estado({ prova: ds(somarDias(H0, 30)) });
  planoFixo(S, H0);
  const ontem = S.agenda[ds(H0)].blocos;
  S.done[ontem[0].id] = 1;
  const amanha = somarDias(H0, 1);
  const pend = listarAtrasados(S, listarTopicos(S, null), amanha);
  assert.equal(pend.length, ontem.length - 1);
  assert.ok(pend.every(b => b.data === ds(H0)));
});

test('atrasados: redistribuir encaixa a partir de hoje, até metade do dia, e some da lista', () => {
  const S = estado({ prova: ds(somarDias(H0, 30)), horas: [4, 4, 4, 4, 4, 4, 4] });
  planoFixo(S, H0);
  const amanha = somarDias(H0, 1);
  const tops = listarTopicos(S, null);
  const n = listarAtrasados(S, tops, amanha).length;
  assert.ok(n > 0);
  assert.equal(redistribuirAtrasados(S, tops, amanha), n);
  assert.equal(listarAtrasados(S, tops, amanha).length, 0);
  const P = planoFixo(S, amanha);
  const hoje = P.dias[0].blocos;
  const atr = hoje.filter(b => b.de === ds(H0));
  assert.ok(atr.length > 0);
  assert.ok(atr.reduce((a, b) => a + b.dur, 0) <= 120);
  const total = P.dias.slice(0, 7).reduce((a, d) => a + d.blocos.filter(b => b.de).length, 0) + S.fila.length;
  assert.equal(total, n);
});

test('atrasados: descartar tira da lista sem mexer no plano', () => {
  const S = estado({ prova: ds(somarDias(H0, 30)) });
  planoFixo(S, H0);
  const amanha = somarDias(H0, 1), tops = listarTopicos(S, null);
  const fixoAmanha = JSON.stringify(S.agenda[ds(amanha)]);
  assert.ok(descartarAtrasados(S, tops, amanha) > 0);
  assert.equal(listarAtrasados(S, tops, amanha).length, 0);
  assert.equal(JSON.stringify(S.agenda[ds(amanha)]), fixoAmanha);
});

test('replanejar: mantém o que já foi feito hoje e refaz o resto', () => {
  const S = estado({ prova: ds(somarDias(H0, 30)), horas: [3, 3, 3, 3, 3, 3, 3] });
  planoFixo(S, H0);
  const feito = S.agenda[ds(H0)].blocos[0];
  S.done[feito.id] = 1;
  S.horas = [1, 1, 1, 1, 1, 1, 1];
  liberarFuturo(S, H0);
  const P = planoFixo(S, H0);
  assert.equal(P.dias[0].blocos[0].id, feito.id);
  assert.ok(P.dias[1].blocos.reduce((a, b) => a + b.dur, 0) <= 60);
});

test('atrasados: bloco que não cabe inteiro é dividido e o resto entra depois', () => {
  const S = estado({ prova: ds(somarDias(H0, 30)), horas: [2, 2, 2, 2, 2, 2, 2] });
  S.fila = [{ id: 'x', top: tid(S.disc[0], S.disc[0].top[1]), tipo: TIPOS.teoria, dur: 60, de: ds(somarDias(H0, -1)) },
            { id: 'y', top: tid(S.disc[1], S.disc[1].top[2]), tipo: TIPOS.teoria, dur: 60, de: ds(somarDias(H0, -1)) }];
  const P = planoFixo(S, H0);
  const atr = P.dias.slice(0, 7).flatMap(d => d.blocos.filter(b => b.de));
  assert.equal(atr.reduce((a, b) => a + b.dur, 0), 120);
  assert.ok(P.dias.every(d => d.blocos.filter(b => b.de).reduce((a, b) => a + b.dur, 0) <= 60));
  assert.equal(S.fila.length, 0);
});

test('alvo: concurso já realizado define a data-alvo pelo prazo escolhido', async () => {
  const { escolherConcurso, mudarPrazo, normalizarDias, dataAlvo, textoFase } = await import('../js/dominio/alvo.js');
  const c = { banca: 'quadrix', codigo: '1-crea', nome: 'CREA-SP', ano: 2025, cargos: ['Analista Técnico'], edital: '10', editalUrl: 'https://x/ed.pdf' };
  const r = escolherConcurso(c, 'realizados', { hoje: H0, dias: '90', bancas: BANCAS });
  assert.equal(r.prova, ds(somarDias(H0, 90)));
  assert.equal(r.alvo.dias, 90);
  assert.equal(r.banca, 'quadrix');
  assert.equal(r.cargo, 'CREA-SP – Analista Técnico');
  assert.equal(r.cargoAlvo, 'Analista Técnico');
  assert.equal(escolherConcurso(c, 'realizados', { hoje: H0, dias: '', cargoFiltro: 'Fiscal', bancas: BANCAS }).cargoAlvo, 'Fiscal');
  assert.equal(normalizarDias('2'), 7);
  assert.equal(normalizarDias(5000), 1095);
  assert.equal(dataAlvo(H0, 30), '2027-01-06');
  const m = mudarPrazo(r.alvo, H0, 30);
  assert.equal(m.prova, '2027-01-06');
  assert.equal(m.alvo.dias, 30);
  assert.equal(textoFase('inscricoes-abertas'), 'inscrições abertas');
});

test('alvo: prova ainda não aplicada não inventa data; banca fora da lista não é aplicada', async () => {
  const { escolherConcurso, mudarPrazo } = await import('../js/dominio/alvo.js');
  const r = escolherConcurso({ banca: 'outra', codigo: 'x', nome: 'TJ', cargos: [] }, 'abertos', { hoje: H0, bancas: BANCAS });
  assert.equal(r.prova, undefined);
  assert.equal(r.banca, undefined);
  assert.equal(r.alvo.modo, 'abertos');
  assert.equal(mudarPrazo(r.alvo, H0, 30), null);
});

test('bancas: as nove bancas do acervo têm perfil', () => {
  for (const b of ['cebraspe', 'fgv', 'fcc', 'vunesp', 'cesgranrio', 'quadrix', 'ibfc', 'funrio', 'consulplan']) assert.ok(BANCAS[b] && BANCAS[b].tipo, b);
});

test('incidência: soma por disciplina, lista assuntos e avisa amostra pequena', async () => {
  const { resumirIncidencia } = await import('../js/dominio/incidencia.js');
  const r = { questoes: 10, cadernos: 4, concursos: 2, anos: [2024, 2026], comAssuntos: ['por'], linhas: [
    { disciplina: 'por', assunto: 'p09', n: 4, nomeDisciplina: 'Língua Portuguesa', nomeAssunto: 'Crase' },
    { disciplina: 'por', assunto: null, n: 1, nomeDisciplina: 'Língua Portuguesa', nomeAssunto: null },
    { disciplina: 'inf', assunto: null, n: 5, nomeDisciplina: 'Informática', nomeAssunto: null }] };
  const v = resumirIncidencia(r);
  assert.deepEqual(v.itens.map(i => [i.codigo, i.n, i.temAssuntos]), [['inf', 5, false], ['por', 5, true]]);
  assert.equal(v.itens[0].frac, 0.5);
  assert.equal(v.anos, '2024 a 2026');
  assert.equal(v.amostraPequena, true);
  const p = resumirIncidencia({ ...r, linhas: r.linhas.filter(l => l.disciplina === 'por') }, 'por');
  assert.deepEqual(p.itens.map(i => [i.nome, i.n]), [['Crase', 4], ['Sem assunto identificado', 1]]);
  assert.equal(p.temAssuntos, true);
});

test('caderno: questões reais ligadas ao tópico do edital mais parecido com o assunto', async () => {
  const { questoesDoCaderno, topicoDoAssunto } = await import('../js/dominio/caderno.js');
  const S = estado();
  const tops = listarTopicos(S, null);
  const crase = tops.find(t => t.t.nome === 'Crase').id;
  assert.equal(topicoDoAssunto('Crase', tops, 'x'), crase);
  assert.equal(topicoDoAssunto('Assunto sem relação nenhuma', tops, 'x'), 'x');
  const [q] = questoesDoCaderno([{ tipo: 'CE', enunciado: 'Item', gabarito: 'C', concurso: 'TJ', ano: 2025, nomeAssunto: 'Crase', vezes: 3, outras: 'TRF 2023', base: 'Texto', contexto: 'Julgue' }], tops, 'x');
  assert.equal(q.top, crase);
  assert.equal(q.base, 'Texto\n\nJulgue');
  assert.match(q.origem, /cobrada em 3 concursos \(também: TRF 2023\)/);
});

test('recortes do acervo: lista, incidência por órgão/cargo e pedidos dos editais', async () => {
  const { listaRecorte, incidenciaRecorte, pedidosEditais } = await import('../js/dominio/resumos.js');
  const l = listaRecorte({ lista: [{ id: 7, nome: 'Tribunal Regional do Trabalho', sigla: 'TRT', uf: 'DF', questoes: 120, concursos: 3, anos: [2022, 2025] }] }, 'orgaos');
  assert.deepEqual(l[0], { chave: '7', nome: 'Tribunal Regional do Trabalho (TRT) – DF', questoes: 120, concursos: 3, periodo: '2022 a 2025' });
  const r = { concursos: 2, anos: [2024, 2024], linhas: [
    { disciplina: 'por', assunto: 'p01', n: 6, nomeDisciplina: 'Língua Portuguesa', nomeAssunto: 'Interpretação' },
    { disciplina: 'por', assunto: null, n: 4, nomeDisciplina: 'Língua Portuguesa', nomeAssunto: null },
    { disciplina: 'con', assunto: null, n: 10, nomeDisciplina: 'Direito Constitucional', nomeAssunto: null }] };
  const v = incidenciaRecorte(r);
  assert.equal(v.total, 20);
  assert.equal(v.periodo, '2024');
  assert.deepEqual(v.itens.map(i => [i.nome, i.n]), [['Direito Constitucional', 10], ['Língua Portuguesa', 10]]);
  const a = incidenciaRecorte(r, 'por');
  assert.deepEqual(a.itens.map(i => [i.nome, i.n, i.frac]), [['Interpretação', 6, 0.6], ['Sem assunto identificado', 4, 0.4]]);
  const e = pedidosEditais({ editais: 12, concursos: 12, cargos: 69, linhas: [
    { disciplina: '', bloco: 'especificos', cargos: 58, editais: 10, questoesMedia: null, nomeDisciplina: '' },
    { disciplina: 'por', bloco: 'basicos', cargos: 53, editais: 5, questoesMedia: 12.5, nomeDisciplina: 'Língua Portuguesa' }] });
  assert.equal(e.itens[0].nome, 'Fora da lista de disciplinas');
  assert.equal(e.itens[0].temDisciplina, false);
  assert.equal(e.itens[1].bloco, 'Básicos');
  assert.ok(Math.abs(e.itens[1].frac - 53 / 69) < 1e-9);
  const ea = pedidosEditais({ editais: 7, concursos: 7, cargos: 69, disciplina: 'por', linhas: [{ assunto: null, cargos: 40, editais: 7, topicos: 596, nomeAssunto: null }] });
  assert.equal(ea.itens[0].nome, 'Tópicos sem assunto da lista');
});
