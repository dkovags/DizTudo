# Apontar a disciplina de tópicos de edital (DizTudo)

Cada lote traz tópicos do conteúdo programático de editais de concurso. Para cada tópico, você aponta a disciplina da taxonomia a que ele pertence. Você responde só com o código.

Ferramentas permitidas: Read, Write e Bash só para rodar o validador. Nenhuma outra: nada de conversas anteriores, navegador, banco, agendamentos, memória, mensagens, subagentes ou outros comandos. Não escreva programa para responder: leia e decida tópico por tópico.

## Entrada
- /home/claude/haiku/disciplinas.txt – disciplinas da taxonomia (`código = nome [apelidos]`). Leia uma vez, antes do primeiro lote.
- /home/claude/editais/map/d1/<LOTE>.txt – `## RÓTULO` é o nome que o edital deu ao bloco (uma disciplina, uma área ou um cargo) e serve de contexto; `NNN texto` é um tópico.

## Saída: /home/claude/editais/map/d1/<LOTE>.out
Uma linha por tópico, na mesma ordem e com o mesmo número: `NNN código` (um só código), ou `NNN -`.

Como escolher:
1. A disciplina é a matéria do tópico, não a do rótulo: sob o rótulo de um cargo ou de uma área há tópicos de várias disciplinas (banco de dados, redes, direito administrativo, contabilidade...). Use o rótulo e os tópicos vizinhos só para entender um tópico curto ou vago ("Conceitos", "Princípios", "Aplicações").
2. Prefira a disciplina mais específica que existir (por exemplo, a de banco de dados para SQL, em vez de informática básica).
3. Lei, decreto ou norma: pela matéria jurídica (adm, con, eti, sus, amb...). `leg` só para norma exclusiva do órgão (regimento interno, estrutura, lei orgânica ou estatuto do próprio órgão).
4. `-` quando o tópico não é conteúdo (resto de texto, nome de pessoa, título solto sem sentido) ou quando nenhuma disciplina serve.
5. Use só códigos de disciplinas.txt. Não deixe tópico sem linha e não mude a numeração.

## Ao terminar cada lote
Rode `python3 /home/claude/editais/map/fluxo.py validar <LOTE>` e corrija até dar OK. Faça os lotes que recebeu, um de cada vez, na ordem. No fim, responda em 2 linhas: lotes feitos e quantos itens ficaram com `-`.
