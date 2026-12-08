# Leitor por regras do conteúdo programático (protótipo)

Lê o conteúdo programático de um edital de abertura sem IA e devolve a estrutura no formato de
`RegrasEdital::promptTodos` (`dataProva`, `comuns`, `cargos` com `disciplinas` e `topicos`). Não roda no servidor:
é ferramenta de quem prepara as estruturas, que depois seguem em lote (migração 050) para
`diztudo.edital_estruturas_prontas`.

- `regras_cebraspe.py` – editais do Cebraspe (seção "DOS OBJETOS DE AVALIAÇÃO"). `ler(texto, dica)` devolve
  `(estrutura, avisos)`. Com aviso, o edital não deve ser aceito sem conferência (vai para a IA).
- `medir.py <pasta de textos> [pasta de saída]` – mede uma pasta de editais (`<id>.txt`) e grava as estruturas limpas.

Medição de 08/12/2026 em 193 editais do Cebraspe: 129 limpos (67%), 31 com suspeita na conferência do resultado,
13 com aviso do leitor e 20 não lidos (14 sem seção de conteúdo), em 4 segundos.

O que o leitor ainda não dá: código da disciplina e ligação do tópico com o assunto da taxonomia. A estrutura sai
só com os nomes e os textos do edital; o servidor reconhece a disciplina pelo nome e liga o tópico pelos pares
publicados da taxonomia (`tax_chaves_publicadas`).

Ajustes (`NIVEIS`, `LONGO`): até que nível da numeração o tópico é dividido e o tamanho máximo do tópico.
