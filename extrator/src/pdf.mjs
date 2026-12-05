// Extração de texto de PDF com o pdf.js (sem desenho), para rodar no Node da hospedagem.
import './polyfill.mjs';
import * as pdfjs from 'pdfjs-dist/legacy/build/pdf.mjs';
import * as pdfWorker from 'pdfjs-dist/legacy/build/pdf.worker.mjs';

globalThis.pdfjsWorker = pdfWorker;   // pdf.js no mesmo processo, sem arquivo de worker separado

export async function extrairTexto(bytes) {
  const tarefa = pdfjs.getDocument({ data: bytes, useSystemFonts: false, isEvalSupported: false, disableFontFace: true, verbosity: 0 });
  const doc = await tarefa.promise;
  const paginas = [];
  for (let p = 1; p <= doc.numPages; p++) {
    const pg = await doc.getPage(p);
    const c = await pg.getTextContent();
    const linhas = [];
    let linha = '', y = null;
    for (const it of c.items) {
      if (!('str' in it)) continue;
      const yy = Math.round(it.transform[5]);
      if (y !== null && Math.abs(yy - y) > 2) { linhas.push(linha.trimEnd()); linha = ''; }
      linha += it.str;
      y = yy;
      if (it.hasEOL) { linhas.push(linha.trimEnd()); linha = ''; y = null; }
    }
    if (linha) linhas.push(linha.trimEnd());
    paginas.push(linhas.join('\n'));
    pg.cleanup();
  }
  await tarefa.destroy();
  return { texto: paginas.join('\n\f\n').replace(/\n{3,}/g, '\n\n').trim(), paginas: paginas.length };
}
