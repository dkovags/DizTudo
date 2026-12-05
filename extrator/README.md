# Extrator de texto de PDF

`src/` empacota o pdf.js (sem desenho) num único arquivo, `backend/bin/pdftexto.mjs`, que o `bin/acervo.php` usa no
servidor quando não há `pdftotext`: `node pdftexto.mjs prova.pdf` imprime `{"texto": "...", "paginas": N}`.

Para gerar de novo: `NODE_PATH=<node_modules com esbuild e pdfjs-dist> ./construir.sh` (pdfjs-dist 6.2.108).
