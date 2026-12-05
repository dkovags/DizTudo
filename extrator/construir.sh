#!/bin/sh
# Gera backend/bin/pdftexto.mjs (pdf.js empacotado, sem dependências) a partir de extrator/src.
# Precisa do esbuild e do pdfjs-dist (NODE_PATH apontando para node_modules com os dois).
set -e
cd "$(dirname "$0")"
esbuild src/cli.mjs --bundle --platform=node --target=node18 --format=esm --minify --legal-comments=none \
  --external:@napi-rs/canvas --outfile=../backend/bin/pdftexto.mjs \
  --banner:js="import { createRequire as __cr } from 'module'; const require = __cr(import.meta.url);" --log-level=warning
