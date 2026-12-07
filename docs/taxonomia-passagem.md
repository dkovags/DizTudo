# DizTudo – taxonomia (PD0022): passagem para continuar a carga

Atualizado em 07/12/2026, 20h30 (horário de Brasília). Escrito para quem continuar o trabalho: outra sessão do Claude, ChatGPT, Gemini ou outro assistente.

Leia antes, na ordem:

1. `docs/passagem.md` – visão geral do projeto, regras permanentes, acessos, projetos do Neon e como trabalhar. Tudo o que está lá continua valendo. A seção 6, item 3, sobre a taxonomia, está desatualizada: este documento a substitui.
2. Este documento inteiro.
3. Os registros vigentes de `admin.backlog_contexto` (banco `portal`), em especial CT0101 e de CT0160 a CT0170.

Não há segredos aqui. Credenciais ficam só no servidor e nunca devem ser pedidas nem coladas no chat.

---

## 1. Resumo em cinco linhas

- A taxonomia nova (disciplinas e assuntos em dois níveis) foi montada e revista no banco central, nas tabelas de preparação `diztudo.tax_prep_*`.
- **O Diego homologou tudo em 07/12/2026, por volta das 20h25:** 101 disciplinas, 3.349 registros de catálogo e 9.919 pares.
- O portal ainda usa a taxonomia antiga: 33 disciplinas e 45 assuntos, em `diztudo.disciplinas` e `diztudo.assuntos`.
- Diego aprovou D1 a D6 (CT0171). A carga real depende da conferência do deploy, do snapshot e da aprovação do resumo da simulação.
- Painel de conferência no ar: https://diztudo.kovags.com/taxonomia (só a conta administradora).

---

## 2. Regras que mais pesam nesta tarefa

O texto completo está em `docs/passagem.md`, seção 2.

- **Travessão:** nunca usar o traço longo, só meia-risca (–). Vale para código, commits, documentos e respostas.
- **Língua:** tudo em português.
- **Neon:**
  - nada destrutivo (drop, delete, truncate, apagar ramo) sem pedido explícito do Diego, nomeando o alvo;
  - a carga só insere e atualiza;
  - criar ramo ou snapshot de segurança também precisa do OK dele (decisão D5).
- **Implantação:** toda mudança de código vai para o GitHub, e o Diego implanta no cPanel em Controle de Versão do Git → diztudo → Atualizar do remoto → Implementar comprometimento de HEAD. Conferir com `curl -s https://kovags.com/api/diztudo/versao`.
- **Migrações:**
  - antes de criar uma, `git pull --rebase` e conferir o último número;
  - a última é a **037**;
  - os números 020, 032 e 033 não existem.
- **Configuração persistente:** pedir aprovação antes de criar cron ou outra configuração persistente.
- **Registro:** cada realização entra em `admin.backlog_contexto` (como fazer na seção 9).

---

## 3. Onde está cada coisa

| O quê | Onde |
|---|---|
| Banco central | Neon, projeto `steep-truth-72186824`, banco `neondb`, esquema `diztudo` |
| Backlog e contexto | Neon, projeto `ancient-glade-79142947`, banco `portal`, tabelas `admin.backlog` e `admin.backlog_contexto` |
| Migrações da preparação | `backend/migrations/036_taxonomia_preparacao.sql` (tabelas, histórico, views) e `037_taxonomia_canonico.sql` (coluna `canonico`, view `tax_prep_canonicos`) |
| Semente original | `backend/sementes/taxonomia_v75.json.gz`, carregada uma vez pela manutenção (`TaxonomiaPreparacaoRepository::carregarSementes`, chamada em `backend/bin/acervo.php`) |
| Painel (interface) | `taxonomia/index.html` e `taxonomia/painel.js`, no GitHub Pages |
| Painel (API) | `GET /taxonomia/painel`: `backend/src/Controller/TaxonomiaController.php` e `backend/src/Repository/TaxonomiaPrepRepository.php`; só administrador, os demais recebem 403 |
| Taxonomia em uso pelo código | `backend/src/Repository/TaxonomiaRepository.php` (lê `disciplinas` e `assuntos` ativos) e `backend/src/Domain/RegrasQuestoes.php` (`usarTaxonomia`, `disciplinas()`, `assuntos()`, `versaoTaxonomia()`; constantes de reserva) |
| Último commit | `c37d497` (painel), implantado e conferido às 20h07 de 07/12/2026 |

O acesso ao banco nas sessões do Claude é pelo conector (MCP) do Neon:

- `run_sql` aceita um comando só;
- vários comandos vão em `run_sql_transaction`;
- sem o conector, peça ao Diego para rodar as consultas no SQL Editor do Neon e colar o resultado.

---

## 4. O modelo de dados da preparação

### 4.1 `diztudo.tax_prep_disciplinas` (101 linhas, todas `homologada`)

Colunas: `codigo` (PK, três letras), `nome`, `area`, `uso`, `origem`, `situacao`, `atualizado_em`.

- `situacao` aceita `vigente`, `candidata`, `homologada` e `descartada`.
- As 14 áreas estão com inicial maiúscula: Artes, Ciências, Direito, Educação, Engenharia, Exatas, Gerais, Gestão, Humanas, Linguagens, Outros, Saúde, Segurança e Tecnologia.
- Em `diztudo.disciplinas`, a área está em minúsculas e sem acento (decisão D1).
- Disciplinas criadas nesta revisão:
  - Etapa 2: `fon` Fonoaudiologia, `rad` Radiologia e Ciências Radiológicas, `tep` Terapia Ocupacional e `bmd` Biomedicina e Análises Clínicas;
  - Etapa 3: `art` Artes e Literatura.
- `lpe` (Legislação Penal Especial) e `out` (Outros conhecimentos específicos) não têm assuntos nem pares. Elas ficam como disciplinas sem lista de assuntos.

### 4.2 `diztudo.tax_prep_catalogo` (3.349 linhas, todas `homologado`)

PK `(disciplina, codigo)`. Colunas: `nome`, `pai`, `nivel`, `papel`, `elegivel`, `origem`, `observacao`, `situacao`, `atualizado_em` e `canonico`.

| Papel | Linhas | Significado | Na carga |
|---|---|---|---|
| Pai | 603 | Nível 1, agrupa folhas, não é elegível para classificar questão | vira assunto com `pai` nulo |
| Folha | 2.719 | Nível 2, elegível, sempre com `pai` existente | vira assunto com `pai` |
| Alias | 20 | Mesmo assunto de outra disciplina; `canonico` = `'disc:codigo'` do canônico | não vira assunto: vira vínculo N:N (seção 6) |
| Agregador | 6 | Códigos antigos que juntavam disciplinas (`bdd:inf11`, `crm:seg03`, `ecv:eng01`, `gti:inf14`, `sau:sau09`, `trn:seg05`); nenhum par aponta para eles | não carregar (decisão D2) |
| Residual | 1 | `out:outn01` "Conteúdo específico ainda não mapeado" | não carregar (decisão D2) |

Integridade conferida em 07/12/2026: nenhuma folha sem pai, nenhum pai com pai, nenhum alias de alias e nenhum registro de catálogo sem disciplina.

Os 33 códigos de disciplina e os 45 assuntos atuais existem no catálogo com o mesmo código e o mesmo nome. Os 45 assuntos atuais (`adm:a01`…`a14`, `con:c01`…`c16`, `por:p01`…`p15`) são **Pai** na taxonomia nova. Por isso as classificações antigas continuam válidas, só que no nível mais geral.

### 4.3 As 20 unificações canônico/alias (decisão do Diego: assunto N:N, um canônico, sem questão duplicada)

| Alias | Canônico |
|---|---|
| `fmc:fmcn01s02` | `ctb:ctb04s03` (Fluxos de caixa) |
| `ppe:ppe10s01` | `con:c03s01` |
| `psi:psin03s01` | `agr:agr05s05` |
| `edu:edu01s04` | `psi:psin01s01` |
| `aqu:aqun02s04` | `urb:urbn02` |
| `emc:emcn02s05` | `fsc:fscn02s05` |
| `cpo:cpon02s02` | `con:c06s04` |
| `est:rlm11` | `est:est02` |
| `est:rlm12` | `est:est01` |
| `lin:lin03s01` | `por:p03` |
| `lin:lin02s01` | `por:p13s03` |
| `gpu:gpu10s01` | `adm:a14s01` |
| `tri:tri01s02` | `con:c15s03` |
| `ctb:ctb07s05` | `fmc:fmcn02s05` |
| `sso:sson02s01` | `con:c16s03` |
| `fil:filn02s05` | `rlm:rlm03s03` |
| `grh:agr07s01` | `grh:grh01s01` |
| `ele:elen01s02` | `con:c06s02` |
| `ele:elen01s03` | `con:c06s03` |
| `adm:a14s03` | `dig:dign01s04` |

A view `diztudo.tax_prep_canonicos` lista cada canônico com as disciplinas e os aliases. Ainda há 56 pares com chave de alias, que a carga reescreve para o canônico. Três desses pares ficam com chave repetida depois da reescrita, por isso é preciso tirar duplicatas.

Homônimos mantidos separados de propósito, por terem sentidos diferentes em cada disciplina: Distribuição, Pontuação, Liquidação, Legalidade, Balanço patrimonial (público e privado), Provisões, Notas explicativas, Conservação preventiva, Execução contra a Fazenda e Sentença (trabalhista e cível).

### 4.4 `diztudo.tax_prep_pares` (9.919 linhas, todas `confirmado` e com `homologado_em`)

Cada par é a combinação única `(rotulo, texto)`:

- `rotulo` é o nome da disciplina como o edital escreveu, `edital_conteudos.nome_original`;
- `texto` é um tópico do conteúdo programático, um elemento de `edital_conteudos.topicos`.

Outras colunas:

| Coluna | Conteúdo |
|---|---|
| `ocorrencias` | quantas vezes o par aparece nos editais (soma 31.523) |
| `origem` | `incremental` 4.848, `exato` 2.763, `grupo_texto` 686, `novo` 1.622 |
| `parecer` | texto livre herdado da planilha |
| `chaves` | lista `'disc:codigo'`, de 1 a 10 chaves; 4.127 pares têm mais de uma |
| `situacao` | `pendente`, `proposto`, `confirmado`, `ajustar`, `lacuna` ou `fora_de_escopo` |
| `etapa` | 2 em 8.484 pares, 3 em 1.435 |
| `homologado_em` | data da homologação |
| `revisor` | `claude` em todos |
| `revisado_em`, `observacao` | data e nota da revisão |

Detalhes das chaves:

- **Chave de nível de disciplina:** `'x:x'` (por exemplo `mfi:mfi`) quer dizer "a disciplina inteira, sem conceito". 119 pares têm só chaves desse tipo (títulos genéricos como "Matemática Financeira"). Outros 28 misturam uma chave assim com chaves de conceito.
- **Chaves para Pai:** 4.393 pares apontam para pelo menos um Pai. É válido: o tópico do edital é amplo.
- **Histórico:** o gatilho `tax_prep_pares_historico` grava em `diztudo.tax_prep_historico` cada mudança de parecer, chaves, situação ou conceitos (12.154 registros).
- **Pares novos:** a função `diztudo.tax_prep_atualizar_ocorrencias()` recalcula as ocorrências a partir de `edital_conteudos`. Pares de editais extraídos depois entram como `novo` e `pendente`. Depois da carga, eles formam a fila de curadoria contínua (seção 6, etapa F).

Views de conferência:

- `diztudo.tax_prep_cobertura`: pares e ocorrências por origem e situação.
- `diztudo.tax_prep_chaves_orfas`: chaves sem conceito. Hoje tem 0 linhas.

### 4.5 O que o portal usa hoje (taxonomia antiga)

| Tabela | Conteúdo hoje | Observação |
|---|---|---|
| `diztudo.disciplinas` | 33 linhas: `codigo` (PK), `nome`, `area`, `apelidos[]`, `ordem`, `ativa` | `apelidos` (sem acento, minúsculas) servem para reconhecer o nome do edital |
| `diztudo.assuntos` | 45 linhas: PK `(disciplina, codigo)`, `nome`, `pai`, `ordem`, `ativo`, FK para `disciplinas` | nenhum com `pai` |
| `diztudo.edital_conteudos` | 2.126 linhas: `nome_original`, `disciplina` (1.476 preenchidas), `topicos` jsonb | uma linha por disciplina de um bloco de edital |
| `diztudo.edital_topicos` | 31.523 linhas: `conteudo_id`, `ordem`, `texto`, `disciplina`, `assunto` (3.602 com assunto, pelo reconhecedor antigo) | uma linha por tópico de edital; **as 31.523 batem com um par** (pelo `nome_original` do conteúdo e pelo `texto`) |
| `diztudo.acervo_questoes`, `diztudo.familias` | vazias no central | as questões ficam nas 6 bases das bancas, com `disciplina` e `assunto` |

Não existem `assunto_disciplina` nem `assunto_alias`. A migração 033 citada nos comentários da 036 e da 037 nunca foi criada: a carga precisa criar essas tabelas (seção 6, etapa A).

Como o código consome a taxonomia:

- `TaxonomiaRepository::carregar()` lê disciplinas ativas e assuntos ativos, e `RegrasQuestoes::usarTaxonomia` passa a usar essa leitura no lugar das constantes.
- `RegrasQuestoes` (linhas ~738 a 771) monta o pedido de classificação para a IA **com todos os assuntos de todas as disciplinas** e valida a resposta contra eles. Com 3.322 assuntos, o pedido explode. **É o principal risco da carga.**
- `EditaisRepository` (linha ~59) reconhece o assunto de cada tópico pelos nomes dos assuntos.
- `AcervoController`, `CadernoService` e `RegrasConsultaAcervo` usam `assuntos()` para filtros, cadernos e validação.
- `versaoTaxonomia()` é o sha1 da lista e fica gravado em cada caderno classificado. Mudar a lista marca os cadernos como classificados com versão antiga.
- A classificação de questões está pausada: as 6 bases estão com `situacao = 'somente_leitura'` em `diztudo.questoes_bases` (PD0021). Isso reduz o risco da virada.

---

## 5. O que foi feito, em ordem

1. **Planilha mestre até a v75:** revisão em várias rodadas por Claude e ChatGPT (origens "Refinamentos vNN" no catálogo).
2. **Migração 036:** tabelas de preparação, histórico e views, carregadas da semente `taxonomia_v75.json.gz` (commits 1b37e46 e 091cae3).
3. **Etapa 2 (validação):**
   - pares `exato`, `incremental` e `grupo_texto` validados;
   - correções de mapeamento por expressão regular desfeitas e refeitas por id (Fonoaudiologia);
   - chave órfã `sau:sau04s01` trocada por `med:sau04s01`;
   - pares que apontavam para Agregadores redirecionados (`sau:sau09` para `edf:edf`, `bdd:inf11` para `bdd:bdd` e refinados, `crm:seg03` para `crm:crm`, `ecv:eng01` para `ecv:ecv04s02`).
4. **Decisão do Diego (assunto N:N):** um assunto pode pertencer a várias disciplinas, com um canônico e sem duplicar questões. Migração 037 (coluna `canonico` e view `tax_prep_canonicos`, commit 5e1e19e), com as 20 unificações da seção 4.3.
5. **Etapa 3 (lacunas e detalhamento):**
   - 342 conceitos criados (origem "Etapa 3 (Claude)") e 1.435 pares revistos;
   - lacunas zeradas;
   - saúde detalhada primeiro por disciplina e depois por conceito, com conferência de amostras (32 sugestões por similaridade corrigidas).
6. **Painel de homologação:**
   - primeiro como artefato no Claude;
   - depois no portal, em `/taxonomia` (commit c37d497, implantado).
7. **Homologação (07/12/2026, ~20h25), por ordem do Diego ("Considere homologado"):**

```sql
update diztudo.tax_prep_disciplinas set situacao='homologada', atualizado_em=now() where situacao='candidata';   -- 101
update diztudo.tax_prep_catalogo   set situacao='homologado', atualizado_em=now() where situacao='candidato';   -- 3.349
update diztudo.tax_prep_pares      set homologado_em=now() where situacao='confirmado' and homologado_em is null; -- 9.919
```

Registros de contexto: CT0160 a CT0167 (etapas 2 e 3), CT0168 (painel no artefato), CT0169 (painel no portal) e CT0170 (homologação e plano da carga).

---

## 6. Plano da carga (preparação → tabelas reais)

### Princípios

- **Sem perda:** a carga só faz inserção e atualização (`insert ... on conflict do update`). Nada é apagado, nem na preparação nem nas tabelas reais.
- **Repetível:** rodar de novo dá o mesmo resultado. A mesma rotina serve para as cargas incrementais da curadoria contínua.
- **Uma transação:** a carga inteira roda numa transação só, com conferências antes e depois. Qualquer falha desfaz tudo.
- **Código antes dos dados:** o código que consome a taxonomia é adaptado e implantado **antes** da carga. A carga não pode ligar no portal 3.322 assuntos que o código atual mandaria inteiros para a IA.

### Etapa A – migração 038 (só estrutura; o portal não muda)

Arquivo `backend/migrations/038_taxonomia_carga.sql`:

1. **`diztudo.assuntos`:** novas colunas `nivel smallint`, `elegivel boolean not null default true` e `origem text`. As colunas existentes continuam.
2. **`diztudo.assunto_disciplina`:** guarda que o assunto canônico também pertence a outra disciplina.
   - Colunas: `disciplina` (FK para `disciplinas`), `assunto_disciplina` e `assunto_codigo` (FK para `assuntos`).
   - PK nas três colunas.
3. **`diztudo.assunto_alias`:** guarda o código antigo ou da outra disciplina.
   - Colunas: `alias_disciplina`, `alias_codigo`, `nome`, `canonico_disciplina` e `canonico_codigo` (FK para `assuntos`).
   - PK `(alias_disciplina, alias_codigo)`.
   - Serve para traduzir chaves e classificações que usem o código do alias.
4. **`diztudo.edital_topico_assuntos`:** ligação N:N de cada tópico de edital com as suas chaves.
   - Colunas: `topico_id` (FK para `edital_topicos` com `on delete cascade`), `disciplina` e `assunto` (nulo quando a chave é da disciplina inteira).
   - Índice único em `(topico_id, disciplina, coalesce(assunto, ''))` e índice em `(disciplina, assunto)`.
5. **Função `diztudo.tax_carregar(simular boolean default true)`:** devolve um resumo em jsonb e executa as etapas C1 a C7.
   - Com `simular = true`, só conta o que faria.
   - O resumo também é gravado em `tax_prep_cargas`, com o arquivo `'importacao:' || now()`.
6. **Permissões:** `grant select` das tabelas novas para `diztudo_api` e `grant execute` da função.

### Etapa B – adaptar o código (implantar junto com a 038 ou logo depois)

1. **`TaxonomiaRepository::carregar()`:** continuar devolvendo disciplinas e assuntos ativos, mais o `pai` e o `elegivel`. Isso preserva as classificações antigas nos Pais.
2. **Classificação (`RegrasQuestoes`, ~738 a 771):** o pedido à IA passa a levar só as **folhas elegíveis das disciplinas prováveis** do caderno, com no máximo umas 3 disciplinas. Duas formas possíveis:
   - em duas fases (primeiro a disciplina, depois o assunto);
   - pelas disciplinas do edital do concurso, que `edital_topico_assuntos` vai informar.

   A validação aceita Folha ou Pai da disciplina e traduz alias para canônico usando `assunto_alias`. É o que o `docs/passagem.md` (seção 6, item 3) já previa.
3. **Reconhecimento de tópicos de edital (`EditaisRepository`, ~59):** procurar primeiro o par `(nome_original, texto)` em `tax_prep_pares` e usar as chaves, com alias reescrito. Só se não achar, cair no reconhecimento por nome. Um par novo entra como pendente pela função de ocorrências.
4. **Filtros e caderno (`AcervoController`, `CadernoService`, interface):** seleção de assunto em dois níveis (Pai e depois Folha) e incidência agregável por Pai.
5. **Testes:**
   - `php backend/tests/rodar.php` (hoje 291 passando);
   - casos novos para o pedido limitado por disciplina, a tradução de alias e o reconhecimento por par;
   - integração com Postgres local, como descrito no `docs/passagem.md`.

### Etapa C – a carga (uma transação, depois do deploy de A e B)

Executar `select diztudo.tax_carregar(true);` para simular, conferir o resumo com o Diego e então `select diztudo.tax_carregar(false);`.

**C0. Conferências que abortam a carga:**

- 0 chaves órfãs;
- todos os registros homologados;
- nenhum alias de alias;
- toda folha com pai Pai existente;
- todo catálogo com disciplina existente;
- todo canônico existente e com papel Pai ou Folha.

**C1. Disciplinas (101):** upsert em `diztudo.disciplinas`.

- `codigo` e `nome` vêm da preparação.
- `area` é normalizada (decisão D1).
- `ordem`: as 33 atuais mantêm a sua; as novas entram depois, por área e nome.
- `ativa` fica `true`.
- `apelidos` = apelidos atuais + nome normalizado + `nome_original` dos editais cujos pares têm todas as chaves só nessa disciplina e ao menos 3 ocorrências (decisão D3).

**C2. Assuntos (3.322 = 603 Pai + 2.719 Folha; 3.277 novos):** upsert em `diztudo.assuntos`.

- Pais primeiro, depois folhas.
- `pai` vem da preparação.
- `nivel` e `elegivel` vêm da preparação (Pai com `elegivel = false`).
- `ordem` segue o código dentro do pai.
- `origem` vem da preparação.
- `ativo` fica `true`.
- Aliases, Agregadores e o Residual não entram.

**C3. `assunto_disciplina` (20):** para cada alias, `(disciplina do alias, canônico)`.

**C4. `assunto_alias` (20):** para cada alias, `(disciplina e código do alias, nome, canônico)`.

**C5. `edital_topico_assuntos` (~48.190 ligações):** para cada `edital_topicos` t:

- buscar o conteúdo c e o par p, com `p.rotulo = c.nome_original` e `p.texto = t.texto`;
- abrir as chaves de p (`unnest(p.chaves)`), trocar alias por canônico e tirar duplicatas;
- `assunto` fica nulo quando a chave é `'x:x'`.

**C6. Chave principal em `edital_topicos` (decisão D4):** preencher `edital_topicos.disciplina` e `assunto` com a primeira chave do par, depois da reescrita. Assim a incidência atual continua funcionando enquanto o resto do código migra para a tabela N:N.

- Quando `edital_conteudos.disciplina` estiver nula, preencher com a disciplina predominante dos tópicos.
- Nunca sobrescrever um valor já preenchido sem registrar no resumo.

**C7. Marcar a preparação:**

- `tax_prep_disciplinas.situacao = 'vigente'` e `tax_prep_catalogo.situacao = 'vigente'`, só nos registros carregados;
- linha em `tax_prep_cargas` com o resumo (contagens de cada etapa e os 3 pares que ficaram com chave repetida depois do alias).

**C8. Conferências depois da carga:**

| Item | Esperado |
|---|---|
| `disciplinas` | 101 |
| `assuntos` | 3.322 |
| Tópicos de edital sem ligação | 0 |
| Ligações | ~48 mil |
| `RegrasQuestoes::versaoTaxonomia()` | muda (esperado) |
| Painel `/taxonomia` | coerente |

### Etapa D – segurança e volta atrás

- **Antes da carga:** snapshot ou ramo do Neon `antes-carga-taxonomia` no projeto central (decisão D5). Isso é configuração persistente, então precisa do OK do Diego.
- **Volta atrás sem apagar nada:**
  - identificar a execução real em `tax_prep_cargas` e usar `resumo.antes` para distinguir inserções de atualizações. Uma chave com valor anterior nulo identifica uma inserção. Os 45 assuntos anteriores têm a linha original registrada. A coluna `origem` também é preenchida nesses 45 assuntos e não identifica inserções;
  - ou restaurar o snapshot, só com pedido explícito do Diego.

### Etapa E – depois da carga

1. **Incidência e resumos:** recalcular `acervo_incidencia` e `acervo_incidencia_cargo` com as ligações novas (rotina existente da manutenção).
2. **Questões:** quando o Diego reativar a classificação (PD0021, piloto de ~20 concursos), as questões passam a ser classificadas nas folhas.
   - As já classificadas nos 45 códigos antigos continuam válidas, como Pai.
   - Reclassificar aos poucos, dentro da quota diária de IA, priorizando os concursos mais recentes. A `taxonomia_versao` de cada caderno mostra o que falta.
3. **Portal:** filtros por disciplina e assunto em dois níveis e incidência por banca e cargo.

### Etapa F – curadoria contínua

- Editais novos geram pares `novo` e `pendente` em `tax_prep_pares` (função de ocorrências, chamada na manutenção).
- Eles são revistos como na Etapa 3, homologados pelo Diego e carregados com `tax_carregar`. Por isso a carga precisa ser incremental e repetível.
- Conceito novo: entra em `tax_prep_catalogo`, é homologado e carregado. Nunca vai direto para `assuntos`.

---

## 7. Decisões aprovadas pelo Diego (CT0171)

| Id | Decisão | Recomendação |
|---|---|---|
| D1 | Formato de `disciplinas.area` | Minúsculas sem acento (`direito`, `saude`), como as 33 atuais, com o rótulo de exibição na interface |
| D2 | Agregadores (6) e Residual (1) | Não carregar; ficam só na preparação, para rastreio |
| D3 | Apelidos das 68 disciplinas novas | Gerar automaticamente (nome normalizado + nomes de edital) e mostrar a lista no resumo da simulação |
| D4 | Chave principal em `edital_topicos` | Preencher com a primeira chave (compatibilidade) e usar `edital_topico_assuntos` como fonte completa |
| D5 | Snapshot ou ramo antes da carga | Sim, um snapshot `antes-carga-taxonomia` do projeto central |
| D6 | Ordem de implantação | A e B juntos num deploy; a carga C só depois de conferido `/versao` |

---

## 8. Próximos passos exatos para quem continuar

1. Ler `docs/passagem.md`, este documento e os registros de contexto vigentes.
2. Consultar a aprovação de D1 a D6 em CT0171.
3. `git pull --rebase` e conferir o último número de migração (esperado 037).
4. Escrever a migração 038 (etapa A) com a função `tax_carregar` e testar num Postgres local com uma amostra.
5. Adaptar o código (etapa B), com testes, e fazer o commit com as linhas de atribuição pedidas no ambiente.
6. Pedir o deploy ao Diego e conferir `/versao`.
7. Com o OK do Diego, criar o snapshot (D5) e aplicar a 038 no Neon.
8. Rodar `select diztudo.tax_carregar(true);`, mostrar o resumo ao Diego e, com o OK, rodar `select diztudo.tax_carregar(false);`.
9. Conferir C8 e o painel `/taxonomia`, e registrar no contexto.
10. Seguir com a etapa E e manter a curadoria contínua (etapa F).

---

## 9. Como registrar no contexto do portal

Banco `portal` do projeto `ancient-glade-79142947`. Não informar `id`, que é gerado. O `codigo` é o próximo CT:

```sql
insert into admin.backlog_contexto
  (codigo, tipo, titulo, texto, backlog, sessao, sessao_rotulo, repositorio, commit_ref, implantacao, implantado_em, vigente)
select 'CT' || lpad((max(substring(codigo from 3)::int) + 1)::text, 4, '0'),
       'estado',                       -- regra, ambiente, procedimento, decisao ou estado
       'PD0022: <título curto>',
       '<o que foi feito, números e onde>',
       '{PD0022}', '<id da sessão>', '<rótulo da sessão>', 'dkovags/DizTudo', '<commit ou nulo>',
       'aplicado', now(), true         -- implantado_em é obrigatório quando implantacao é 'implantado' ou 'aplicado'
  from admin.backlog_contexto where codigo like 'CT%';
```

---

## 10. Consultas úteis

```sql
-- situação geral da preparação
select (select count(*) from diztudo.tax_prep_disciplinas where situacao='homologada') disc,
       (select count(*) from diztudo.tax_prep_catalogo where situacao='homologado') catalogo,
       (select count(*) from diztudo.tax_prep_pares where homologado_em is not null) pares,
       (select count(*) from diztudo.tax_prep_chaves_orfas) orfas;

-- conceitos e pares por disciplina (o mesmo que o painel usa)
-- ver backend/src/Repository/TaxonomiaPrepRepository.php

-- quantas ligações a carga vai criar
with r as (
  select p.ocorrencias,
         array(select distinct coalesce(c.canonico, k) from unnest(p.chaves) k
               left join diztudo.tax_prep_catalogo c on c.disciplina||':'||c.codigo = k) ks
    from diztudo.tax_prep_pares p)
select sum(ocorrencias * cardinality(ks)) from r;   -- 48.190 em 07/12/2026

-- tópicos de edital que batem com um par (precisa ser 100%)
select count(*), count(p.id) from diztudo.edital_topicos t
  join diztudo.edital_conteudos c on c.id = t.conteudo_id
  left join diztudo.tax_prep_pares p on p.rotulo = c.nome_original and p.texto = t.texto;
```
