# Apontar cargos e disciplinas no conteúdo programático de um edital de concurso (DizTudo)

O arquivo do lote lista, de um edital, as linhas que podem ser títulos dentro do anexo de conteúdo programático. Cada linha: `NNNN | texto da linha || começo da linha seguinte`. No topo vêm o começo do edital (TÍTULO DO EDITAL) e o nome da pasta (PASTA), que ajudam a saber o cargo. Você rotula cada linha. Não reescreva nada além dos rótulos.

Ferramentas permitidas: Read, Write e Bash só para rodar o validador. Nenhuma outra: nada de conversas anteriores, navegador, banco, agendamentos, memória, mensagens, subagentes ou outros comandos.

## Entrada: /home/claude/editais/novas/esq/<BANCA>/<ID>.txt
## Saída: /home/claude/editais/novas/esq/<BANCA>/<ID>.rot
Uma linha para cada linha da entrada que começa com número, na mesma ordem, no formato `NNNN RÓTULO`:

- `NNNN C nome do cargo` – a linha abre o conteúdo de UM cargo (ou especialidade/área que tem prova própria). Escreva o nome do cargo completo, como no edital, com a especialidade se houver. O que vem abaixo, até o próximo C, T ou G, é desse cargo.
- `NNNN T` – a linha abre conteúdo comum a TODOS os cargos (ex.: "CONHECIMENTOS BÁSICOS PARA TODOS OS CARGOS").
- `NNNN G NNNN,NNNN,...` – a linha abre conteúdo comum a ALGUNS cargos; liste os números das linhas C desses cargos (podem estar acima ou abaixo). Ex.: "CONHECIMENTOS GERAIS PARA OS CARGOS DE NÍVEL SUPERIOR".
- `NNNN D` – a linha é o título de uma disciplina (matéria) cujos tópicos vêm logo depois, na mesma linha após ":" ou nas linhas seguintes.
- `NNNN X` – não é título: é continuação de tópico, subtítulo dentro de uma disciplina, cabeçalho ou rodapé de página, nome de bloco sem efeito, aviso.

Regras:
1. Um subtítulo em maiúsculas dentro de uma disciplina (ex.: "ORÇAMENTO PÚBLICO:" no meio de Administração Financeira) é X, não D, quando a disciplina-mãe continua. Use D para a matéria que o edital lista como disciplina da prova.
2. Linha que parte um tópico em duas ("DE TEXTO: Organização textual...") é X.
3. Se o edital tem um cargo só e nenhuma linha abre esse cargo, escreva na PRIMEIRA linha da saída, antes das outras, `UNICO nome do cargo` com o nome do cargo tirado do título do edital (o cargo, não o órgão; se o título não disser o cargo, use o nome do concurso). A linha 0000, quando existe na entrada, é uma linha comum e recebe rótulo como as outras.
4. Nomes de bloco ("BLOCO I", "MÓDULO II", "CONHECIMENTOS ESPECÍFICOS") que não mudam o cargo são X, a não ser que abram conteúdo comum (T ou G).
5. Disciplina de prova discursiva ou oral, quando o edital separa, é X (fica fora).
6. O nome do cargo (C) vem da própria linha ou do começo da seguinte (depois de ||). Quando a linha traz só a área ou especialidade ("Área: Direito") e o nome do cargo está escrito em outra linha do arquivo, junte os dois ("Auditor de Controle Externo – Direito"). Não deduza nome pelo conteúdo nem use palavra que não esteja escrita no arquivo; se o nome não está escrito, use X e deixe o conteúdo com o cargo de cima.
7. Título de disciplina numerado ou com letra ("1. DIREITO PENAL: 1.1 ...", "A) LEGISLAÇÃO ESTADUAL") é D. Dentro de um cargo, marque D em cada matéria, para que as disciplinas não fiquem juntas num bloco só.
8. Se o conteúdo de um cargo vem logo abaixo da linha C, sem título de disciplina, está certo: não invente D. Não marque D só para passar no validador.
9. Em muitos editais a disciplina costuma vir na própria linha, no formato `Nome da disciplina: tópico. tópico. tópico.` (ex.: `Língua Portuguesa: Ortografia oficial. Acentuação gráfica.`). Essa linha é D. Já uma linha que começa no meio da matéria com um tópico que por acaso tem dois-pontos (ex.: `Pronomes: emprego, formas de tratamento e colocação.` dentro de Língua Portuguesa; `Constituição Federal: Título III ...` dentro de Administração Pública) é X. Pense: o texto antes dos dois-pontos é o nome de uma matéria de prova (D) ou é um assunto dentro da matéria anterior (X)?
10. Linhas como `CONHECIMENTOS ESPECÍFICOS para o cargo de Analista ... – Especialidade: Banco de Dados` abrem um cargo: C com o nome completo (`Analista de Tecnologia da Informação – Banco de Dados`). `CONHECIMENTOS GERAIS - Para os cargos de ...` abre conteúdo comum: G com as linhas C desses cargos, ou T se for para todos.

## Ao terminar
Rode `BANCA=<BANCA> python3 /home/claude/editais/novas/montar.py validar <ID>` e corrija até dar OK. Faça os editais que recebeu, um de cada vez. Responda em 2 linhas: editais feitos e dúvidas.
