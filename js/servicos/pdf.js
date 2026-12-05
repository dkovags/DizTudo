// Leitura de PDF no navegador (pdf.js), página por página. O arquivo não sai do aparelho.

const PDFJS = 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/';

function carregarScript(src) {
  return new Promise((ok, er) => {
    const s = document.createElement('script');
    s.src = src; s.onload = ok; s.onerror = er;
    document.head.appendChild(s);
  });
}

export async function lerPaginas(file, aoAvancar = () => {}) {
  if (!window.pdfjsLib) {
    await carregarScript(PDFJS + 'pdf.min.js');
    await carregarScript(PDFJS + 'pdf.worker.min.js');
  }
  const doc = await window.pdfjsLib.getDocument({ data: await file.arrayBuffer() }).promise;
  const pages = [];
  for (let i = 1; i <= doc.numPages; i++) {
    const pg = await doc.getPage(i);
    const c = await pg.getTextContent();
    pages.push(c.items.map(x => x.str + (x.hasEOL ? '\n' : ' ')).join(''));
    aoAvancar(i, doc.numPages);
  }
  return pages;
}

export async function lerTexto(file, aoAvancar) {
  if (/\.txt$/i.test(file.name) || file.type === 'text/plain') return file.text();
  return (await lerPaginas(file, aoAvancar)).join('\n');
}

export const semTexto = txt => txt.replace(/\s/g, '').length < 200;
