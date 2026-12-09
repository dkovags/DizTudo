# Ligar tópicos de edital aos assuntos da taxonomia (DizTudo)

Cada lote traz tópicos do conteúdo programático de editais de concurso, todos da(s) mesma(s) disciplina(s). Para cada tópico, você aponta o(s) assunto(s) da taxonomia que ele cobre. Você responde só com códigos.

Ferramentas permitidas: Read, Write e Bash só para rodar o validador. Nenhuma outra: nada de conversas anteriores, navegador, banco, agendamentos, memória, mensagens, subagentes ou outros comandos. Não escreva programa para responder: leia e decida tópico por tópico.

## Entrada: /home/claude/editais/map/b1/<LOTE>.txt
- Linha 1: `DISCIPLINAS:` código(s) da(s) disciplina(s) do lote.
- Linha 2: `ARQUIVOS:` os arquivos de assuntos dessas disciplinas. Leia todos antes de responder. Neles, a linha com `[GRUPO]` é o assunto amplo e as linhas recuadas abaixo dela são os assuntos específicos do grupo.
- `## RÓTULO` é o nome que o edital deu à disciplina (contexto dos tópicos que vêm abaixo).
- `NNN texto` é um tópico.

## Saída: /home/claude/editais/map/b1/<LOTE>.out
Uma linha por tópico, na mesma ordem e com o mesmo número: `NNN códigos`, com 1 a 3 códigos separados por vírgula, sem espaços.

Como escolher:
1. O tópico trata de um assunto específico: o código dele (`a03s02`). Se trata de dois ou três, liste-os.
2. O tópico é amplo e cobre o grupo inteiro, ou mais de três assuntos do mesmo grupo: o código do GRUPO (`a03`).
3. O tópico é da disciplina, mas nenhum grupo serve, ou é o nome da própria disciplina: o código da disciplina (`adm`).
4. O tópico não é de nenhuma disciplina do lote (resto de texto, nome de pessoa, título solto, assunto de outra matéria): `-`.
5. Lei, decreto ou norma citada: o assunto que trata daquela norma ou da matéria dela.
6. Use só códigos que estão nos arquivos do lote. Se o lote tem mais de uma disciplina e o mesmo código existe em duas, escreva `disciplina:código`.
7. Não deixe tópico sem linha e não mude a numeração.
8. Lote com mais de uma disciplina: a primeira é a do edital e as outras são vizinhas, que guardam parte da matéria (por exemplo, segurança da informação e redes para Noções de Informática; Matemática e Estatística para Raciocínio Lógico). Procure o assunto em todos os arquivos e use o mais específico, de qualquer uma delas. O código da primeira disciplina sozinho (`inf`, `rlm`) só serve para título genérico ou quando nenhum assunto de nenhum arquivo cobre o tópico.

Exemplo de saída:
```
001 a03s02
002 a03
003 a07s01,a07s04
004 adm
005 -
```

## Ao terminar cada lote
Rode `python3 /home/claude/editais/map/fluxo.py validar <LOTE>` e corrija até dar OK. Faça os lotes que recebeu, um de cada vez, na ordem. No fim, responda em 2 linhas: lotes feitos e quantos itens ficaram com `-`.
