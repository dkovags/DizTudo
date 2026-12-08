# Leitor por regras do conteúdo programático (protótipo)

Lê o conteúdo programático de um edital de abertura sem IA e devolve a estrutura no formato de
`RegrasEdital::promptTodos` (`dataProva`, `comuns`, `cargos` com `disciplinas` e `topicos`). Não roda no servidor:
é ferramenta de quem prepara as estruturas, que depois seguem em lote (migração 050) para
`diztudo.edital_estruturas_prontas`.

- `regras_cebraspe.py` – editais do Cebraspe (seção "DOS OBJETOS DE AVALIAÇÃO"). `ler(texto, dica)` devolve
  `(estrutura, avisos)`. Com aviso, o edital não deve ser aceito sem conferência (vai para a IA).
- `regras_fgv.py` – protótipo para a FGV: converte o anexo "CONTEÚDO PROGRAMÁTICO" para as convenções do leitor do
  Cebraspe. Em 153 editais lê limpos só 15: o nome do cargo vem numa linha solta, sem numeração, e ainda não é
  reconhecido com segurança.
- `medir.py <pasta de textos> [pasta de saída]` – mede uma pasta de editais (`<id>.txt`) e grava as estruturas limpas.

Medição de 08/12/2026 em 193 editais do Cebraspe: 121 limpos (63%), 38 com suspeita na conferência do resultado,
14 com aviso do leitor e 20 não lidos (14 sem seção de conteúdo), em 5 segundos.

## Ligação do tópico com o assunto (`fluxo.py`)

O leitor dá só os nomes e os textos do edital. A ligação com a taxonomia é feita por subagentes Haiku, que respondem só
com códigos, em lotes de 140 tópicos e com cache (o mesmo tópico na mesma disciplina é respondido uma vez):

- passagem D (`instrucoes_disciplina.md`): a disciplina de cada tópico, quando o rótulo do edital não é o nome exato de
  uma disciplina, ou quando a passagem B devolveu `-`;
- passagem B (`instrucoes_topicos.md`): por disciplina, até 3 assuntos do tópico (assunto, grupo ou a disciplina inteira).

`python3 fluxo.py preparar` cria os lotes que já podem ser criados; `validar <LOTE>` confere uma resposta; `montar` grava
as estruturas completas, com `disciplina` e `topicos` no formato `{"texto", "assuntos"}`. `php validar_dir.php <pasta>`
confere as estruturas com as regras do servidor. Os caminhos apontam para a área de trabalho de quem roda.

Rodada de 08/12/2026: 117 editais, 77.992 tópicos (36 mil pares únicos), 163 lotes D e 272 lotes B em cerca de 40 minutos
com 6 subagentes; 99,9% dos tópicos ligados, 15% só no nível da disciplina. Amostra de 60 ligações conferida à mão:
cerca de 92% corretas.

Segunda rodada (08/12/2026): 101 editais do Cebraspe baixados; 65 lidos limpos entre os que ainda não tinham
estrutura. O cache cobriu 60% dos tópicos; o resto levou 60 lotes D e 158 lotes B.

Ajustes do leitor (`NIVEIS`, `LONGO`): até que nível da numeração o tópico é dividido e o tamanho máximo do tópico.
