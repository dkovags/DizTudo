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

## Outras bancas (`outras/`, 09/12/2026)

Para bancas sem leitor por regras próprio (Vunesp, Consulplan e as próximas). `BANCA=<banca>` em todos os comandos.

1. `instrucoes_baixar.md`: baixar os textos dos editais para `texto/<banca>/`.
2. `esqueleto.py <ids>`: acha o anexo de conteúdo e lista as linhas candidatas a título (cargo, bloco, matéria).
3. Subagentes Haiku rotulam cada linha (`instrucoes.md`: C, T, G, D, X e UNICO); `montar.py validar <id>` confere o formato.
4. `conferir.py <ids>`: monta cada edital e segura o que não pode ser carregado (sem cargo, cargo sem conteúdo ou sem
   Língua Portuguesa quando os outros têm, matéria repetida, nome de matéria que é conteúdo ou cargo, anexo de conteúdo em
   mais de um trecho, parte do anexo fora de qualquer matéria). `retidos_manual.txt` guarda os que o relatório da
   rotulagem apontou. Saída: `aprovados.txt` e `retidos.txt` em `esq/<banca>/`.
5. `fluxo.py preparar`/`montar` com `LISTA=aprovados.txt`, `SAIDA=saida/<banca>`, `FINAL=final_<banca>N`, `DESCARTAR_SEM=1`.
6. `conferir_final.py` (`FINAL=...`): segura o edital em que uma matéria de nome conhecido tem a maioria dos tópicos ligada
   a outra matéria (conteúdo de outro bloco caiu dentro dela) ou em que mais de 20% dos tópicos, fora bibliografia, foram
   descartados. Saída: `finais_ok.txt` e `finais_retidos.txt`.
7. `separar_cauda.py` (`FINAL=...`), antes da conferência final: separa a cauda de uma matéria de cargo que é conteúdo
   específico colado nela e dá nome de matéria ao primeiro bloco sem título que é Português ou Matemática.
8. `lote.py <sufixo> [max]`: gera os lotes gzip, sem os editais já enviados (`enviados_*.txt`); envio e registro como
   nas outras bancas.

Segunda passada da Vunesp (09/12/2026, noite): o leitor passou a reconhecer título de matéria numerado em minúsculas
("2. Noções de Direito" com "2.1." abaixo) e a ler todos os anexos de conteúdo do edital (magistratura), saltando o
cabeçalho de página "ANEXO II / CONTEÚDO PROGRAMÁTICO". 41 editais retidos foram rotulados de novo; 36 enviados a mais.

Primeira carga (09/12/2026): Vunesp, 180 editais com anexo de conteúdo, 117 aprovados na primeira conferência e 89
enviados depois da segunda; Consulplan, 6 com anexo e 4 enviados. Falta ler dois anexos de conteúdo no mesmo edital
(magistratura: Anexo I e Anexo II), título de matéria colado no fim da linha anterior e cargo cujo nome só aparece no
título do edital.
