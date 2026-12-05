// node pdftexto.mjs arquivo.pdf  →  imprime {"texto": "...", "paginas": N} (usado pelo bin/acervo.php quando não há pdftotext)
import { readFileSync } from 'node:fs';
import { extrairTexto } from './pdf.mjs';

const arq = process.argv[2];
if (!arq) { console.error('uso: node pdftexto.mjs arquivo.pdf'); process.exit(2); }
try {
  const r = await extrairTexto(new Uint8Array(readFileSync(arq)));
  process.stdout.write(JSON.stringify(r));
} catch (e) {
  console.error(String(e && e.message || e));
  process.exit(1);
}
