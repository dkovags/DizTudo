# DizTudo – documento de passagem (07/12/2026, 01h)

Para quem continuar o trabalho (outra sessão do Claude, ChatGPT ou outro assistente). Leia tudo antes de mexer.
Não há segredos aqui: credenciais ficam só no servidor e nunca devem ser pedidas ou coladas no chat.

## 1. O que é o projeto

DizTudo é uma plataforma pessoal de estudo para concursos públicos do Diego Kovags Moreira:

- acervo de provas, gabaritos e editais de 15 bancas;
- plano de estudos;
- caderno de questões reais classificadas por disciplina e assunto.

| Peça | Onde fica |
|---|---|
| Backend | PHP 8 no cPanel, em `kovags.com/api/diztudo` |
| Interface | GitHub Pages (`diztudo.kovags.com`), arquivos na raiz do repositório (`index.html`, `js/`, `css/`) |
| Repositório | GitHub `dkovags/DizTudo`, público; backend em `backend/` |
| Bancos | Neon Postgres: um central e 6 bases de questões |
| PDFs e textos extraídos | Armazenamento S3 do Neon, um projeto por banca |
| Backlog e contexto entre sessões | Banco `portal` do projeto Neon `ancient-glade-79142947` |

## 2. Regras permanentes do Diego (obrigatórias)

1. Nunca usar travessão (o traço longo). Só meia-risca (–).
2. Escrever em português.
3. Toda alteração de código precisa chegar ao portal para ele testar. Commit no GitHub e o Diego implanta no cPanel em: Controle de Versão do Git → diztudo → Atualizar do remoto → Implementar comprometimento de HEAD. Para conferir: `curl -s https://kovags.com/api/diztudo/versao`, que devolve o commit no ar.
4. Segredos fora do Git e nunca repetidos no chat. Não digitar senhas nem strings de conexão por ele.
5. Pedir aprovação antes de criar cron ou outra configuração persistente.
6. Nada destrutivo no Neon (drop, delete, truncate, apagar ramo) sem pedido explícito dele, nomeando o alvo.
7. Coleta de provas:
   - fontes primárias primeiro;
   - respeitar robots.txt e os termos dos sites;
   - não contornar captcha, Cloudflare ou login;
   - User-Agent `DizTudo/1.0 (estudo pessoal; kovags.com)`.
8. Antes de criar uma migração, fazer `git pull` e conferir o último número (já houve números repetidos entre sessões).
9. Registrar cada realização e cada mudança de escopo no contexto do portal (seção 4).

## 3. Acesso necessário

- **Repositório:** clonar `dkovags/DizTudo`, sempre `git pull --rebase` antes de commitar, porque outras sessões publicam com frequência.
- **Banco de dados:** as sessões do Claude usam o conector (MCP) do Neon. Sem ele, quem continuar não acessa o banco diretamente: peça ao Diego para rodar as consultas no console do Neon (SQL Editor) e colar o resultado. Nunca peça a string de conexão.
- **Testes locais:** Postgres 16 local.
  - Unidade: `php backend/tests/rodar.php` (282 testes).
  - Integração: `DIZTUDO_TESTE_PG='postgresql://postgres@127.0.0.1:5433' php backend/tests/bases_integracao.php` (77), `processar_integracao.php` (15) e `backup_dados_integracao.php` (20).
  - Interface: `node --test tests/*.mjs` (28).

### Projetos do Neon

| Uso | Projeto |
|---|---|
| Central (catálogo, filas, editais, taxonomia) | `steep-truth-72186824` |
| Base cebraspe (últimos 10 anos) | `crimson-mud-97915994` |
| Base cebraspe_antigas | `small-sun-21191105` |
| Base fcc | `crimson-fog-89427472` |
| Base fgv | `steep-king-99318951` |
| Base grupo_a (Vunesp, Cesgranrio, IBFC, Quadrix, Consulplan) | `weathered-silence-06572564` |
| Base grupo_b (Funrio, IADES, AOCP, Idecan, IBGP, Fundatec, UFG) | `bitter-leaf-49520552` |
| Portal (backlog e contexto) | `ancient-glade-79142947`, banco `portal` |

Armazenamentos: um projeto `diztudo-arquivos-*` por banca, registrados em `diztudo.acervo_armazenamentos`. O texto extraído de cada PDF fica no objeto do PDF com o sufixo `.txt.gz`.

O servidor usa o driver `neon_http`: dentro de uma transação, as leituras vêm antes das escritas.

## 4. Backlog e contexto (fonte oficial)

- **Backlog:** tabela `admin.backlog`, no banco `portal`, também visível em `kovags.com/portal/#restrito/backlog`.
  - Códigos: PD (pendência), PR (preocupação), SG (sugestão), ER (erro).
  - Na inclusão, não informe `codigo`: o banco numera.
  - Ao alterar, `versao = versao + 1` e `atualizado_em = now()`.
- **Contexto entre sessões:** tabela `admin.backlog_contexto`.
  - Ao começar, leia os registros com `vigente = true`.
  - Ao terminar cada mudança, insira um registro com: `tipo` (regra, ambiente, procedimento, decisao ou estado), `titulo`, `texto`, `backlog` (lista de códigos), `sessao`, `sessao_rotulo`, `repositorio`, `commit_ref` e `implantacao` (pendente, implantado, aplicado ou nao_se_aplica).
  - Quando um registro for superado: `vigente = false` e `substituida_por` com o id do novo.

Leia em especial: CT0001 (regras), CT0003 (ambiente), CT0020 (numeração das migrações), CT0021 (plano da carga), CT0023 (virada para documentos e filas), CT0026 a CT0028 (separação) e CT0027 (taxonomia).

## 5. Estado em 07/12/2026, 01h

### Acervo

| Item | Número |
|---|---|
| Arquivos catalogados | 96 mil |
| PDFs guardados | 43.946 (30.374 documentos únicos) |
| Textos extraídos | 39.833 |
| Cadernos de prova objetiva com texto | 14.895, de 2.244 concursos |
| Discursivas (1.359) e padrões de resposta (1.969) | PDF guardado, texto ainda não extraído (PD0023) |

### Estrutura (já aplicada)

- **Filas** (migração 030): `documentos` guarda um registro por sha256; o estado de cada etapa fica em `fila_pdf`, `fila_texto` e `fila_questoes`. As colunas antigas de `acervo_arquivos` (`status`, `pdf_status`, `questoes_*`, `texto_armazenado`, `objeto`, `deposito`...) não são mais atualizadas e só serão removidas com autorização (PD0003).
- **Situações da `fila_questoes`** (migração 031): `pendente`, `separado`, `revisar`, `sem_questoes`, `classificado`, `falhou`. Colunas novas: `formato`, `nivel`, `problemas`, `com_gabarito`, `separado_em`.
- **Bases de questões** (bancas/007, nas 6 bases): `cadernos.formato`, `cadernos.nivel`, `cadernos.modelo_ia` e `questoes.tipo`.

### Classificação

Está pausada: as 6 bases estão com `situacao = 'somente_leitura'` em `diztudo.questoes_bases`. Só reativar com o OK do Diego (PD0021).

### Limpeza do banco central

Os textos copiados no banco (cerca de 8 mil restantes às 00h24) estão sendo zerados pela manutenção, sempre depois de conferir o texto no armazenamento. Quando a consulta abaixo der 0, rodar `VACUUM FULL diztudo.acervo_arquivos` (autorizado pelo Diego):

```sql
select count(*) from diztudo.acervo_arquivos a
  join diztudo.documentos d on d.id = a.documento_id
 where d.texto_armazenado and (a.texto is not null or a.texto_gz is not null);
```

### Último commit e deploy

- **Último commit:** e880ef8. Precisa de deploy do Diego para a separação começar a rodar na manutenção.
- **Último deploy conferido:** 3443067 (a virada para documentos e filas).

## 6. Plano da carga das questões (aprovado, CT0021)

Três etapas, cada uma com sua fila:

1. **Separar** (sem IA, já pronto em e880ef8):
   - `SeparacaoService` separa cada caderno e detecta o formato (certo/errado, múltipla ou misto) e o nível do cargo;
   - confere numeração, alternativas e gabarito;
   - marca o caderno como `separado`, `revisar` ou `sem_questoes`;
   - roda na manutenção (180 s por rodada) e pelo comando `php backend/bin/acervo.php separar [max] [segundos] [bancas]`, que mostra um relatório por banca.
2. **Classificar** (IA, quota de 400 pedidos por dia):
   - pega só cadernos `separado`;
   - manda para a IA apenas questões cujo `hash` ainda não foi classificado;
   - grava `modelo_ia`, `taxonomia_versao`, formato, nível e tipo de cada questão.
3. **Carregar:** gravação na base certa, com gabarito, famílias, resumo e incidência (hoje acontece junto com a classificação, em `QuestoesRepository::gravar`).

### Próximos passos, em ordem

1. **Depois do deploy de e880ef8,** acompanhar a separação em massa:

   ```sql
   select situacao, formato, count(*) from diztudo.fila_questoes group by 1, 2;
   ```

   O relatório por banca vem de `SeparacaoRepository::relatorio()`. Investigar as bancas com muitos `revisar` ou `sem_questoes` olhando a coluna `problemas`.
2. **Ajustar os separadores (SG0032)** com amostras reais. Para pegar um texto, use o caminho `<objeto do documento>.txt.gz` no armazenamento da banca do documento. Código em `backend/src/Domain/RegrasQuestoes.php`: `separar`, `formato`, `separarMultipla`, `separarCertoErrado`, `alternativas`, `alternativasNaLinha`, `sequencia`, `sequenciaComAlternativas` e `conferir`. Cada caso novo ganha um teste em `backend/tests/rodar.php`.
   - Limitações conhecidas: colunas fora de ordem na extração (Quadrix) e PDF digitalizado (IADES, que depende de OCR, SG0014).
3. **Taxonomia (PD0022).** Atualização de 07/12/2026, 20h30: homologada no banco de preparação; o estado atual e o plano da carga estão em `docs/taxonomia-passagem.md`, que substitui este item. Histórico: estava na planilha https://claude.ai/artifact/QkihijDFFEBpaLTdaAwy9q:
   - aba Disciplinas: 93 propostas, com colunas de Decisão e Observação;
   - aba Assuntos: primeira versão rasa, de 256 linhas.

   O Diego decidiu: dois níveis (assunto e subassunto, coluna `pai` de `diztudo.assuntos`), muito mais disciplinas, e o nível do cargo registrado em cada caderno. Depois que ele revisar as disciplinas:
   - montar os subassuntos (de 1.200 a 1.500) por grupo de disciplinas, para revisão;
   - inserir em `diztudo.disciplinas` e `diztudo.assuntos`;
   - fazer o pedido à IA levar só os subassuntos das disciplinas prováveis do caderno.
4. **PR0009 e PR0010:** a IA passa a ver comando e fim do enunciado (cerca de 700 caracteres; hoje `MAX_CARACTERES = 300`), e o enunciado deixa de ser cortado em 2.000 caracteres (`ItensRepository::gravar`, subir para 8.000 e marcar o corte).
5. **ER0004:** pedir ao Diego as últimas linhas de `public_html/api/diztudo/acervo_fgv.log`.
6. **Piloto:** cerca de 20 concursos recentes, metade FGV e metade Cebraspe. O Diego confere umas 50 questões. Medir espaço por questão, pedidos por caderno e taxa de acerto, e calibrar o limiar das famílias (0,55, PD0006).
7. **Reativar a classificação** só com o OK do Diego:

   ```sql
   update diztudo.questoes_bases set situacao = 'ativa' where situacao = 'somente_leitura';
   ```

8. **Carga por banca**, dos concursos mais recentes para os mais antigos, acompanhando o tamanho das bases (limite de 1 GB cada, alerta em 850 MB, PR0007).

## 7. Outras pendências relevantes do backlog

| Código | Assunto |
|---|---|
| PD0003 | Remover as colunas antigas de `acervo_arquivos` (pedir autorização) |
| PD0011 | Remover `acervo_questoes` e `acervo_bases` (pedir autorização) |
| PD0020 e PD0023 | Discursivas: ligar a extração de texto e depois escrever o separador delas |
| PD0024 | Conferir os 2.424 arquivos da FGV marcados como `prova_outro_tipo` |
| SG0037 | Bloco de cada questão com o edital como segunda fonte (`RegrasQuestoes::blocos` já usa os títulos do caderno e o nome do arquivo) |
| (credenciais) | Trocar as credenciais expostas em chats antigos, quando tudo estiver estável |

## 8. Como trabalhar

- Ler o código antes de mudar: a regra de domínio fica em `backend/src/Domain`, o acesso ao banco em `backend/src/Repository` e o fluxo em `backend/src/Application`. A linha de comando é `backend/bin/acervo.php` (manutenção, operários, separar, editais, textos, backup).
- Rodar todos os testes antes de cada commit.
- Mensagem de commit em português, explicando o porquê.
- Depois de publicar, pedir o deploy ao Diego e conferir com `/versao`.
- Registrar no contexto do portal (seção 4).
