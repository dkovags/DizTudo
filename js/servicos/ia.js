// Serviço de IA. Os pedidos (prompts) ficam aqui e valem para os dois ambientes: no protótipo vão ao Claude
// da página (capacidade "sample"); no portal vão à API do DizTudo (servicos/ia-api.js), que guarda a chave.
// Sem IA, criarIA(null) devolve { disponivel: false } e as telas escondem os recursos.
import { gabaritosValidos } from '../dominio/bancas.js';
import { trechoEdital } from '../dominio/provas.js';

const espera = ms => new Promise(r => setTimeout(r, ms));

export function criarIA(sample) {
  if (!sample) return { disponivel: false };

  async function json(prompt) {
    for (let k = 0; k < 3; k++) {
      try { return await sample.json(prompt, { modelTier: 'default' }); }
      catch (e) {
        if (e && e.code === 'rate_limited' && k < 2) { await espera(10000 * (k + 1)); continue; }
        if (e && e.code === 'not_granted') throw e;
        return null;
      }
    }
    return null;
  }

  return {
    disponivel: true,

    async gerarQuestoes({ banca, cargo, topico, roteiro, n }) {
      if(Array.isArray(roteiro)){
        const slots=roteiro.slice(0,Math.min(10,n));
        if(!slots.length)return [];
        const tipo=banca.tipo==='CE'?'CE':'ME';
        const linhas=slots.map((r,i)=>({id:i+1,disciplina:r.discNome,assunto:r.paiNome||null,conteudo:r.nome,nivel:r.top&&r.top.p<0.4?'fácil a médio':'médio a difícil'}));
        const formato=tipo==='CE'?'Afirmação Certo/Errado; alternativas vazias; gabarito C ou E.':'Cinco alternativas sem letras no texto; gabarito A a E.';
        const prompt='Elabore questões inéditas de concurso no estilo de '+banca.nome+'. Cargo de referência: '+(cargo||'não especificado')+'. '+formato+' Uma questão por id do roteiro JSON, sem repetir questões, estritamente no conteúdo indicado. Cite fundamentação verificável pertinente (legal quando aplicável). Responda somente JSON {"questoes":[{"id":1,"enunciado":"...","alternativas":[],"gabarito":"...","fundamentacao":"...","comentario":"...","pegadinha":"..."}]}. Roteiro: '+JSON.stringify(linhas);
        const r=await sample.json(prompt,{modelTier:'default'});
        const ids=new Set(), validos=gabaritosValidos(tipo), out=[];
        for(const q of Array.isArray(r?.questoes)?r.questoes:[]){
          const id=Number(q?.id),g=String(q?.gabarito??'').trim().toUpperCase(),slot=slots[id-1];
          if(!Number.isInteger(id)||!slot||ids.has(id)||typeof q.enunciado!=='string'||!q.enunciado.trim()||!validos.includes(g))continue;
          if(tipo==='ME'&&(!Array.isArray(q.alternativas)||q.alternativas.length!==5||q.alternativas.some(a=>typeof a!=='string'||!a.trim())))continue;
          if(tipo==='CE'&&Array.isArray(q.alternativas)&&q.alternativas.length)continue;
          ids.add(id);out.push({...q,alternativas:tipo==='CE'?[]:q.alternativas,gabarito:g,tipo,top:slot.top?.id??null,origem:'Inédita (IA) · '+slot.discNome+' · '+slot.nome});
        }
        return out;
      }
      const nivel = topico.p < 0.4 ? 'fácil a médio' : 'médio a difícil';
      const prompt = `Você elabora questões de concursos públicos brasileiros. Crie ${n} questões INÉDITAS no estilo da banca ${banca.nome}: ${banca.estilo}.
Cargo: ${cargo}. Disciplina: ${topico.d.nome}. Tópico: ${topico.t.nome}. Nível: ${nivel}.
Regras: cada questão precisa de fundamentação precisa e vigente (artigo com número da lei, súmula ou tese). Não copie questões reais. Varie os subtemas. ${banca.tipo === 'CE' ? 'Cada item é uma afirmação para julgar como Certo (C) ou Errado (E); equilibre C e E; "alternativas" deve ser lista vazia.' : 'Cada questão tem exatamente 5 alternativas, sem letras no texto; gabarito é A, B, C, D ou E.'}
Responda SOMENTE com JSON válido: {"questoes":[{"enunciado":"...","alternativas":[],"gabarito":"C","fundamentacao":"...","comentario":"explicação curta do porquê","pegadinha":"o detalhe que a banca explora"}]}`;
      const r = await sample.json(prompt, { modelTier: 'default' });
      const ok = gabaritosValidos(banca.tipo);
      return ((r && r.questoes) || [])
        .filter(q => q && q.enunciado && ok.includes(String(q.gabarito).trim().toUpperCase()) && (banca.tipo === 'CE' || (Array.isArray(q.alternativas) && q.alternativas.length === 5)))
        .map(q => ({ ...q, gabarito: String(q.gabarito).trim().toUpperCase(), tipo: banca.tipo, top: topico.id, origem: 'Inédita gerada por IA' }));
    },

    async explicarItem(q) {
      const r = await sample(`Explique, em até 120 palavras, por que o gabarito oficial deste item do Cebraspe é ${q.gabarito === 'C' ? 'CERTO' : 'ERRADO'}. Cite a fundamentação (lei e artigo, súmula ou entendimento consolidado) e aponte o detalhe que a banca explorou. Se o gabarito parecer questionável à luz da legislação atual, diga isso claramente. Responda em texto simples, sem markdown.\n\n${q.base ? 'Texto-base ou comando:\n' + q.base + '\n\n' : ''}Item:\n${q.enunciado}`, { modelTier: 'default' });
      return r.text;
    },

    async listarCargosEdital(txt) {
      const r=await sample.json('Identifique somente os cargos e especialidades explicitamente previstos neste edital de concurso público. Não invente nem complete nomes. Responda JSON {"cargos":["cargo – especialidade"]}. Se não identificar, devolva lista vazia. Texto:\n'+trechoEdital(txt),{modelTier:'default'});
      return [...new Set((Array.isArray(r?.cargos)?r.cargos:[]).filter(c=>typeof c==='string'&&c.trim()).map(c=>c.trim().slice(0,300)))].slice(0,300);
    },

    async extrairEdital(txt, cargoAlvo) {
      return sample.json(`Extraia a estrutura deste edital de concurso público brasileiro. Responda SOMENTE com JSON válido: {"cargo":"","banca":"cebraspe|fgv|fcc|vunesp|cesgranrio|quadrix|ibfc|funrio|consulplan|iades|aocp|idecan|ibgp|fundatec|ufg|outra","dataProva":"AAAA-MM-DD ou vazio","disciplinas":[{"nome":"","bloco":"basicos|especificos|especializados|complementares","nomeBloco":"","questoes":0,"topicos":[""]}]}. Use os tópicos do conteúdo programático, curtos e sem numeração. Em "bloco", diga se a disciplina está nos conhecimentos básicos (também chamados gerais ou comuns), específicos, especializados ou complementares, e em "nomeBloco" o nome do bloco como está no edital; se o edital não separar blocos, deixe os dois vazios. ${cargoAlvo ? `Considere apenas o cargo "${cargoAlvo.replace(/"/g, '')}" e as disciplinas cobradas dele.` : 'Se houver vários cargos, use o primeiro com conteúdo completo.'} Em "questoes", use o número de questões da disciplina na prova objetiva, se o edital informar. Texto do edital:\n\n${trechoEdital(txt)}`, { modelTier: 'default' });
    },

    // Separa os itens de um trecho de caderno e classifica cada um num tópico (t0, t1...).
    async separarTrecho(txt, listaTopicos, primeiro) {
      return json(`Você recebe um trecho do texto de um caderno de prova objetiva do Cebraspe, com itens numerados para julgar como Certo ou Errado. Extraia TODOS os itens numerados deste trecho.
Para cada item: "n" (número do item), "texto" (texto literal do item, sem o número), "base" (id do texto-base ou comando a que o item se vincula, definido em "bases"; "" se o texto-base não estiver neste trecho), "top" (id do tópico do edital que o item cobra, da lista abaixo; "" se nenhum servir).
Em "bases", coloque cada texto-base ou comando que aparece neste trecho ("Julgue os itens...", textos, situações hipotéticas, tabelas), literal, com um id curto.
Ignore capa, instruções gerais, cabeçalhos e rodapés repetidos e folha de rascunho.${primeiro ? ' Inclua também "meta" com o órgão, o cargo e o ano da prova, a partir do cabeçalho.' : ''}
Responda SOMENTE com JSON válido: {"meta":{"orgao":"","cargo":"","ano":""},"bases":[{"id":"b1","texto":"..."}],"itens":[{"n":1,"texto":"...","base":"b1","top":"t0"}]}

Tópicos do edital:
${listaTopicos}

Trecho:
${txt}`);
    },

    async lerGabarito(txt) {
      const r = await json(`Extraia o gabarito definitivo deste documento do Cebraspe. Use "X" para item anulado. Responda SOMENTE com JSON: {"cargo":"","respostas":{"1":"C","2":"E"}}\n\n${txt.slice(0, 30000)}`);
      if (!r || !r.respostas) return null;
      const resp = {};
      Object.entries(r.respostas).forEach(([n, v]) => { v = String(v).toUpperCase(); resp[+n] = v === 'C' || v === 'E' ? v : 'X'; });
      return resp;
    },

    // Devolve, para cada aula (a0, a1...), ids de tópicos (t0, t1...).
    async associarAulas(listaTopicos, listaAulas) {
      const r = await json(`Associe cada aula de um curso preparatório aos tópicos do edital que ela cobre (de 0 a 3 tópicos por aula; use só ids da lista). Responda SOMENTE com JSON: {"assoc":{"a0":["t3"],"a1":[]}}\n\nTópicos do edital:\n${listaTopicos}\n\nAulas:\n${listaAulas}`);
      return r && r.assoc ? r.assoc : null;
    },
  };
}
