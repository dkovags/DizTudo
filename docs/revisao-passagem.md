# Cadernos em revisão: passagem para outra IA (ChatGPT/Codex ou Gemini)

Atualizado em 08/12/2026. Repositório `dkovags/DizTudo`, branch `main`. Leia antes `docs/passagem.md` (visão geral) e as regras do Diego no fim deste documento.

## 0. Situação (atualizado em 08/12/2026, 01h)

O Claude fez as etapas A, B (parte geral) e C abaixo. **Não refaça.** Commits:
- e1f7a56: quarentena por questão (`RegrasIntegridade::defeituosas` e `conferir`) e separador de múltipla escolha tolerante a questões fora de ordem (`RegrasQuestoes::faixaComAlternativas`). Em amostra real, os cadernos já separados ficaram idênticos e 10 de 12 cadernos em revisão passaram. Deploy às 00h52: 6.048 cadernos (revisão e sem questões) voltaram para a separação.
- 4b1a28f e 0153e4d: pacotes ZIP viram uma parte por PDF (migração 043, aplicada); `acervo.php reabrir-pacotes` no deploy.
- 2064c5b: gabarito da Cebraspe de 2025 em diante (grade com zeros), que deixava 457 de 655 cadernos recentes sem gabarito.

O que sobra depois que o servidor terminar de separar: conferir no Neon os cadernos que continuarem em `revisar` e atacar os padrões que restarem, banca por banca (seção 4, etapa B), sempre medindo antes e depois em amostra real e conferindo que os cadernos já separados não mudam.

## 1. O problema

A separação (`SeparacaoService`) lê o texto de cada caderno de prova objetiva e quebra em questões. Quando a conferência acha qualquer defeito, o caderno inteiro vai para `situacao = 'revisar'` em `diztudo.fila_questoes` e não entra nas bases de questões. Em 08/12/2026 eram **4.257 cadernos (186 mil questões)**:

| Banca | Cadernos | Problemas mais comuns (cadernos afetados) |
|---|---|---|
| Cesgranrio | 1.480 | alternativas_incompletas 1.449; questoes_ausentes_no_caderno 568; numeracao_com_buracos 443 |
| FCC | 582 | alternativas_incompletas 520; numeracao_com_buracos 98 |
| Cebraspe | 489 | numeracao_com_buracos 290; questoes_ausentes_no_caderno 290 |
| Vunesp | 348 | alternativas_incompletas 338 |
| Quadrix | 254 | pacote_zip_pendente 254 (o arquivo é um ZIP com vários PDFs) |
| IBFC | 230 | alternativas_incompletas 193 |
| Idecan | 214 | alternativas_incompletas 206 |
| FGV | 204 | alternativas_incompletas 188 |
| Fundatec, Funrio, AOCP, IADES, UFG, Consulplan, IBGP | 456 | alternativas_incompletas na maioria |

Para atualizar os números, rode no Neon central (projeto `steep-truth-72186824`, schema `diztudo`):

```sql
select a.banca, count(*) cadernos, sum(q.questoes) questoes
  from diztudo.fila_questoes q join diztudo.acervo_arquivos a on a.id = q.arquivo_id
 where q.situacao = 'revisar' group by 1 order by 2 desc;
```

## 2. Onde está a regra

- `backend/src/Domain/RegrasQuestoes.php` → `separar($banca, $texto, &$formato)`: separa por banca e formato (certo/errado, múltipla de 4 ou 5, misto). `conferir()` aponta buracos na numeração e alternativas incompletas.
- `backend/src/Domain/RegrasIntegridade.php` → `conferir($questoes, $gabarito)`: **qualquer** problema bloqueia o caderno (`bloqueia = $p !== []`). Uma única questão com 4 alternativas em vez de 5 segura as outras 59.
- `backend/src/Application/SeparacaoService.php`: decide `separado` ou `revisar` e grava os problemas em `fila_questoes.problemas` (texto[], no formato `codigo:quantidade`).
- `backend/src/Domain/RegrasPacotes.php`: reconhece os ZIPs da Quadrix (`pacote_zip_pendente`) e conta os PDFs dentro (`pdfs_no_pacote:N`), mas ainda não desmembra cada PDF num caderno próprio.

Significado dos códigos:

| Código | O que quer dizer |
|---|---|
| alternativas_incompletas:N | N questões de múltipla escolha sem 4 ou 5 alternativas não vazias (ou certo/errado com alternativas) |
| numeracao_com_buracos:N | faltam N números entre a primeira e a última questão |
| numeracao_duplicada:N | N números repetidos |
| questoes_ausentes_no_caderno:N | o gabarito tem N números que a separação não achou |
| questoes_sem_resposta_no_gabarito:N | N questões separadas sem resposta no gabarito pareado |
| tipos_misturados:N | múltipla de 4 e de 5 no mesmo caderno |
| sem_gabarito | não achou gabarito (não bloqueia sozinho) |

## 3. Como pegar o texto de um caderno

O texto fica no armazenamento S3 do Neon de cada banca, gzip, no objeto `documentos.objeto || '.txt.gz'`:

```sql
select a.id, a.banca, a.nome_arquivo, d.objeto, d.deposito, s.endpoint, s.bucket
  from diztudo.acervo_arquivos a
  join diztudo.documentos d on d.id = a.documento_id
  join diztudo.acervo_armazenamentos s on s.banca = a.banca and s.ordem = d.deposito
 where a.id = <id>;
```

Com o MCP do Neon: ache o projeto pelo nome (`diztudo-arquivos-<banca>`), o branch pelo subdomínio `br-...` do endpoint, gere a URL com `presign_storage_object` (download, 600 s) e baixe. Sem MCP, peça os textos ao Diego. Nunca use credenciais do `config.php`.

Amostras recentes (id e problemas):

- Cesgranrio: 266990, 266988, 266987, 266986 (2 alternativas incompletas e 20 a 39 ausentes: provável gabarito de vários cadernos ou numeração por tipo de prova)
- FCC: 155928 e 155925 (26 e 45 buracos), 155919, 155913
- Cebraspe: 11415, 11414, 11413, 11412 (1 ou 2 buracos)
- Vunesp: 162647, 162605 (ausentes), 162586
- FGV: 231411, 231396, 231394, 96366
- IBFC: 176022, 176010, 175992; Idecan: 259854, 259634, 259625; Fundatec: 185023, 185017
- Quadrix (ZIP): 253303 (11 PDFs), 252542, 252538, 252529

## 4. Plano recomendado (em ordem)

**Etapa A: quarentena por questão (maior ganho, sem IA).** Em vez de bloquear o caderno inteiro, carregar as questões boas e segurar só as defeituosas. Estimativa em 08/12/2026: **3.276 cadernos e cerca de 158 mil questões** liberados com a regra "sem número duplicado, até 2 buracos e no máximo 10% das questões com alternativas incompletas". Desenho sugerido:
1. `RegrasIntegridade::conferir` passa a devolver também a lista de números defeituosos e um `bloqueia` só para os casos graves (duplicados, mais de 2 buracos, mais de 10% defeituosas, pacote ZIP).
2. A carga (`ClassificacaoService::carregar`) grava só as questões boas e registra os números segurados em `fila_questoes.problemas` (por exemplo `questoes_seguradas:3,17,41`).
3. Testes em `backend/tests/rodar.php` (unidade) e `backend/tests/bases_integracao.php` (Postgres local).
Essa etapa pode ficar com o Claude; se for com outra IA, combine antes com o Diego para não haver trabalho em dobro.

**Etapa B: correção do separador por banca**, começando pela Cesgranrio (1.480). Para cada banca:
1. Baixe 10 a 20 textos de amostra e reproduza localmente: `php -r 'require "backend/src/bootstrap.php"; $f=null; $l=DizTudo\Domain\RegrasQuestoes::separar("cesgranrio", file_get_contents("t.txt"), $f); ...'`.
2. Ache o padrão (cabeçalho repetido no meio da questão, alternativa quebrada em duas colunas, numeração reiniciada por disciplina, gabarito de vários tipos de prova).
3. Corrija em `RegrasQuestoes`, com teste novo em `rodar.php` usando um trecho anonimizado em `backend/tests/amostras/`.
4. Meça antes e depois na amostra (quantos sairiam de `revisar`) e confira que nenhuma amostra que já era `separado` piora.

**Etapa C: ZIPs da Quadrix (261).** Desmembrar cada PDF do pacote num caderno próprio (`RegrasPacotes::desmembrar` já existe para o texto). Os 4 cadernos da SEE-DF (2022 e 2025) estão aqui e são prioridade do Diego.

## 5. Como reabrir os cadernos depois de uma correção

A separação só pega cadernos `pendente` ainda não separados. Depois de implantada uma correção, os cadernos da banca precisam voltar para `pendente` com `separado_em = null`. É uma alteração no Neon: **peça ao Diego** (ou ao Claude, com a autorização dele). Em seguida, a rotina do servidor separa de novo e a carga grava nas bases sozinha.

## 6. Como entregar

1. Commit em `main` com testes passando: `php backend/tests/rodar.php` e `DIZTUDO_TESTE_PG='postgresql://postgres@127.0.0.1:5432' php backend/tests/bases_integracao.php`.
2. Mensagem de commit em português, explicando o padrão corrigido e o ganho medido na amostra.
3. O Diego implanta pelo cPanel (Controle de Versão do Git → diztudo → Atualizar do remoto → Implementar comprometimento de HEAD) e confere com `curl -s https://kovags.com/api/diztudo/versao`.

## 7. Regras do Diego (obrigatórias)

- Nunca usar travessão (só meia-risca –). Textos em português.
- Segredos fora do Git e nunca repetidos no chat; não digitar senhas nem strings de conexão.
- Nada destrutivo no Neon sem pedido explícito dele. Nenhuma escrita no Neon fora do que ele autorizar.
- Pedir aprovação antes de criar *cron* ou outra configuração persistente.
- Toda alteração de código precisa chegar ao portal para ele testar (deploy acima).
- Coleta: fontes primárias primeiro; respeitar robots.txt e termos; não contornar captcha, Cloudflare ou login.

## 8. Estado do resto (para não atrapalhar)

- 8.745 cadernos `separado` estão sendo carregados nas bases sem IA (comando `acervo.php carregar`, disparado a cada rodada do servidor; commit 161d1e3). Situação nova: `carregado`.
- O Claude classifica de hora em hora numa tarefa agendada e grava em `diztudo.classificacoes_prontas`; o servidor aplica essas classificações sozinho.
- A classificação automática por IA continua pausada (PD0021). A IA paga prevista é o Claude Haiku pela API (bloco `ia.classificacao` do `config.php`).
