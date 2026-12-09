# Baixar textos de editais de abertura (DizTudo)

Ferramentas permitidas: Read, Bash (só curl, gunzip, ls, test, wc, mkdir), mcp__Neon__run_sql (só o SELECT abaixo) e mcp__Neon__presign_storage_object. Carregue as duas do Neon com ToolSearch "select:mcp__Neon__run_sql,mcp__Neon__presign_storage_object". Nenhuma outra: nada de escrita no banco, agendamentos, memória ou subagentes.

Você recebe: BANCA, PROJETO, BRANCH e uma faixa (OFFSET e LIMITE).

1. Rode mcp__Neon__run_sql com project_id `lively-cherry-46934510` e max_rows 200:
   select id, objeto from (select distinct on (documento_id) id, objeto from diztudo.acervo_arquivos where banca = '<BANCA>' and tipo = 'edital_abertura' and status = 'extraido' and texto_armazenado order by documento_id, id) x order by id offset <OFFSET> limit <LIMITE>
2. Para cada linha: se /home/claude/editais/novas/texto/<BANCA>/<id>.txt já existe com tamanho > 0, pule. Senão, chame mcp__Neon__presign_storage_object com project_id `<PROJETO>` (o depósito da banca; NÃO use lively-cherry-46934510, que é só para o SELECT), branch_id `<BRANCH>`, bucket_name `provas`, object_key = objeto + `.txt.gz` (exatamente, pode ter espaços), operation `download`, expires_in_seconds 900. Depois rode `curl -s "<url>" | gunzip > /home/claude/editais/novas/texto/<BANCA>/<id>.txt` (crie a pasta antes; pode juntar vários curl num só comando Bash).
3. Se der erro numa chave, anote o id e siga.

Não mostre URLs na resposta. No fim, confira com `wc -c` que os arquivos têm tamanho > 0 e responda em 2 linhas: quantos baixados, quantos pulados e os ids que falharam.
