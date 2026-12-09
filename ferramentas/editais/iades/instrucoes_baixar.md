# Baixar textos de editais da lista (DizTudo)

Ferramentas permitidas: Read, Bash (só curl, gunzip, ls, test, wc) e mcp__Neon__presign_storage_object (carregue com ToolSearch "select:mcp__Neon__presign_storage_object"). Nenhuma outra: nada de banco, agendamentos, memória ou subagentes.

Sua lista é /home/claude/editais/iades/<LISTA>.tsv: cada linha tem `id<TAB>chave`. Para cada linha:
1. Se /home/claude/editais/iades/texto/<id>.txt já existe com tamanho > 0, pule.
2. Chame mcp__Neon__presign_storage_object com project_id `twilight-pine-75091176`, branch_id `br-royal-term-bbxjdibn`, bucket_name `provas`, object_key = a chave exatamente como está (pode ter espaços), operation `download`, expires_in_seconds 900.
3. Rode `curl -s "<url>" | gunzip > /home/claude/editais/iades/texto/<id>.txt` (pode juntar vários curl num só comando Bash).

Não mostre URLs na resposta. No fim, confira com `wc -c` que os arquivos têm tamanho > 0 e responda em 2 linhas: quantos baixados, quantos pulados e os ids que falharam.
