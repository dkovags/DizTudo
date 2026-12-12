# Handoff: migração das bases do DizTudo para a Oracle Cloud

De Claude para Codex, 10/12/2026. Leia antes o `AGENTS.md`, cujas regras de aprovação, segredos e deploy valem para tudo o que está aqui.

## 1. Objetivo

Tirar as bases do DizTudo do Neon gratuito, onde cada branch tem limite de 1 GB e a central já está em 791 MB, e levá-las para um PostgreSQL 17 próprio em duas VMs Ampere *Always Free* da Oracle (região sa-saopaulo-1). Requisitos: custo zero, sem perda de dados e com caminho de volta em cada etapa.

**Entram:**

| Base | Projeto Neon | Tamanho (10/12) | Chave no `config.php` |
|---|---|---|---|
| Central | lively-cherry-46934510 (branch br-winter-bar-b60xwh5c) | 791 MB | `db.url` |
| Grupo A (Vunesp, Cesgranrio, IBFC, Quadrix, Consulplan) | weathered-silence-06572564 | 319 MB | `questoes_bases.grupo_a` |
| Cebraspe (últimos 10 anos) | crimson-mud-97915994 | 263 MB | `questoes_bases.cebraspe` |
| FCC | crimson-fog-89427472 | 215 MB | `questoes_bases.fcc` |
| FGV | steep-king-99318951 | 141 MB | `questoes_bases.fgv` |
| Grupo B (Funrio e bancas novas) | bitter-leaf-49520552 | 104 MB | `questoes_bases.grupo_b` |
| Cebraspe antigas | small-sun-21191105 | 35 MB | `questoes_bases.cebraspe_antigas` |

O total é de cerca de 1,9 GB, todas em PostgreSQL 17. As seis bases de questões têm as mesmas 9 tabelas, a extensão `pg_trgm` em `public` e o papel `diztudo_api` (leitura e escrita só no schema `diztudo`). A central tem 62 tabelas e só `plpgsql`.

**Não entram:**

- Os projetos `diztudo-arquivos-*` e `diztudo-acervo-*` (us-east-1, PG 18). São o armazenamento S3 dos PDFs (`ClienteS3`, chaves `armazenamento*` do config) e continuam no Neon por enquanto.
- `steep-truth-72186824` (proibido), `splitapp`, `diacerto*`, `pdtic` e "POO 2026.2 JDBC".

**Regra:** nada é apagado no Neon. As bases antigas ficam sem escrita, como cópia fria, por 30 dias depois do corte. A exclusão só acontece com pedido explícito do Diego.

## 2. O que já foi verificado

| Item | Resultado | Onde ver |
|---|---|---|
| PHP do cPanel | 8.2.36 (`/opt/alt/php82`, CloudLinux) | `diztudo.backup_execucoes`, tarefa `diag_portas` (central) |
| Extensões | O Diego ativou `pdo_pgsql` e `pgsql` em 10/12. Teste de conexão direta (só leitura) com a central: ok, 76 ms | mesma tabela, chave `pdo_central` |
| Portas de saída do cPanel | Todas abertas: 5432, 5433, 6543, 443, 80, 8443, 3306, 22, 2083 | mesma tabela |
| Latência do cPanel | 1 ms até a OCI São Paulo e 5 ms até o Neon sa-east-1 | mesma tabela |
| *Driver* atual | `db.driver = neon_http` (SQL por HTTPS). Existia porque faltava `pdo_pgsql`, o que já está resolvido | `backend/config/config.example.php` |

O *driver* vale para tudo: `App::conectar` e `BasesQuestoes::doConfig` leem o mesmo `db.driver`. Com `pdo`, o `PdoDatabase` conecta tanto no Neon quanto em qualquer outro PostgreSQL, porque só acrescenta `options=endpoint` quando o *host* termina em `.neon.tech`. Por isso dá para trocar o *driver* antes de trocar os *hosts*.

## 3. Provisionamento das VMs (PD0031)

Decisão do usuário em 10/12/2026: duas Ampere A1 prioritárias, duas AMD Micro provisórias e complementares, até quatro simultâneas.

| Nome | Shape | OCPU | RAM | Disco |
|---|---|---:|---:|---:|
| diztudo-bd | VM.Standard.A1.Flex | 1 | 6 GB | 50 GB |
| diztudo-processamento | VM.Standard.A1.Flex | 1 | 6 GB | 50 GB |
| diztudo-micro-1 (antiga Systems) | VM.Standard.E2.1.Micro | 1/8 | 1 GB | 50 GB |
| diztudo-micro-2 | VM.Standard.E2.1.Micro | 1/8 | 1 GB | 50 GB |

Limite Always Free: 2 OCPU/12 GB Ampere, duas Micro e 200 GB de volumes em conjunto. Referência: https://docs.oracle.com/en-us/iaas/Content/FreeTier/freetier_topic-Always_Free_Resources.htm.

Workflow existente oracle-criar-maquina.yml, agendamento a cada 15 minutos, rodadas curtas com novas tentativas em intervalos de 3 minutos quando possível. Sem corte em 16/12. Script infra/oracle/provisionar.py verifica região principal, existência e cotas antes de cada criação; tenta A1 antes das AMD; uma criação aceita por rodada para permitir atualização de uso. Só desabilita após as quatro RUNNING. Não remover nem redimensionar existentes; se cotas/uso não forem verificáveis, parar a rodada com aviso. Sem mudança da modalidade da conta, sem autorização de gasto.

Em 11/12, inventário identificou duas AMD operacionais. Systems foi renomeada para diztudo-micro-1 (execução 48709775740, CT0259); o volume de inicialização foi ampliado de 47 para 50 GB após backup completo AVAILABLE (execução 48710107219, CT0260). A VM permaneceu RUNNING; a expansão da partição/sistema de arquivos interno ainda precisa ser verificada por SSH. Ambas as AMD têm 50 GB de volume, total atual 100 GB e projetado 200 GB com as duas A1. O provisionador reconhece os nomes atuais e deve continuar tentando as duas Ampere, sem criar uma terceira AMD.

### Arquitetura provisória aprovada em 11/12/2026

Enquanto as Ampere não estiverem disponíveis, a diztudo-micro-2 será o servidor provisório PostgreSQL 17 para as sete bases e a diztudo-micro-1 será responsável por coleta e processamento dos dados (extração, filas e tarefas auxiliares). Não aguardar as Ampere para preparar a infraestrutura provisória. Não confundir a definição de funções com serviços já implantados. Preservar os serviços e dados existentes na antiga Systems; inventariar o sistema interno e confirmar o acesso SSH antes de instalar componentes. A classificação geral continua pausada até autorização específica.

A micro-2 deve ser dedicada ao banco, com configuração conservadora para 1 GB de RAM: proposta inicial de shared_buffers=128 MB, work_mem=1 MB, maintenance_work_mem=32 MB, max_connections=15, swap de 2 GB se necessária e espaço disponível. Calibrar com medições de memória, conexões e latência; restaurações e manutenção pesadas em série. Na micro-1, limitar coleta/processamento a um trabalhador por vez inicialmente, sem OCR ou extração paralela intensiva até testes de recursos. Esses parâmetros são propostas para homologação da F1, não configurações aplicadas.

As fases F1 a F5 passam a admitir a micro-2 como destino inicial, mantendo os portões de aprovação de cada fase, a validação por base, a reversão e a preservação do Neon. Quando as A1 forem provisionadas e homologadas, transferir o PostgreSQL da micro-2 para diztudo-bd e as tarefas pesadas da micro-1 para diztudo-processamento, mediante ensaio, cópia final, validação e corte aprovado. Manter as AMD como infraestrutura complementar, sem descartar ou apagar recursos. Após o corte, atualizar conexões e responsabilidades somente com aprovação. A micro-2 poderá ser destinada a coleta auxiliar/monitoramento após a migração; a micro-1 continuará a coleta.

Situação em 11/12/2026, tarde (Duet, CT0265): a última rodada agendada antes da correção, [48760849482](https://github.com/dkovags/DizTudo/actions/runs/48760849482), viu micro-1 e micro-2 RUNNING, uso [0 OCPU A1, 0 GB A1, 2 Micro, 100 GB] e as duas A1 recusadas com InternalError *Out of host capacity*: falta de capacidade da região, não cota nem defeito do script. O defeito real era de agendamento: o *cron* de 15 minutos do GitHub disparou só 3 rodadas desde 09/12. Correção em 2dadce4 e 187c6da: cada execução dura até 340 minutos, tenta a cada 3 minutos, trata 429 como espera, usa o inventário como piso de uso, cria uma VM por vez e não cancela execução em curso; *timeout* ambíguo continua encerrando a rodada. Primeira execução longa: [48812385950](https://github.com/dkovags/DizTudo/actions/runs/48812385950), a partir das 15:20 UTC.

A micro-2 está com PostgreSQL 17.12 instalado, configurado e homologado localmente (detalhes no documento de acesso, seção 5). Achado: o *kernel* reserva 448 MiB para *kdump* (crashkernel=1G-64G:448M), deixando 498 MiB de MemTotal; removê-la exige reinício e aprovação.

Situação anterior: indisponibilidade de capacidade, 4 OCPU rejeitadas por cota. Execução antiga 48679541086. Conferir o novo Actions e registrar o resultado real no contexto PD0031. O arquivo de chave SSH pública e o segredo OCI existentes continuam os mesmos. Não expor credenciais. Próximas fases exigem os portões de aprovação da seção 5.

## 4. Arquitetura de destino

- **Sistema e banco:** Oracle Linux 9 (a imagem que o workflow usa) ou Ubuntu 24.04, com PostgreSQL 17 do repositório oficial PGDG.
- **Organização:** um cluster com um *database* por base: `central`, `q_fcc`, `q_grupo_a`, `q_grupo_b`, `q_cebraspe`, `q_cebraspe_antigas` e `q_fgv`. O schema `diztudo` é mantido. Nesta etapa a API não muda; só mudam as URLs.
- **Extensão:** `pg_trgm` no schema `public` das bases de questões.
- **Papéis:**
  - `diztudo_api`, com os mesmos privilégios de hoje (leitura e escrita no schema `diztudo`, uso das sequências);
  - um dono por *database*, usado na carga;
  - autenticação `scram-sha-256`;
  - senhas geradas na VM e levadas ao `config.php` do servidor por um passo de deploy, no padrão de `backend/bin/trocar-central.php`. Elas nunca passam pelo chat nem pelo Git.
- **Rede:**
  - porta 5432 aberta só para o IP de saída do cPanel (está em `diag_portas.ip_saida`), na *Security List* da OCI e no *firewall* da VM;
  - `hostssl` no `pg_hba.conf`. Um certificado autoassinado basta para `sslmode=require`; Let's Encrypt em `db.kovags.com` permite `verify-full`.
- **SSH:** só por chave. Para operar sem SSH de fora, a recomendação é um *runner* autohospedado do GitHub Actions na VM, só com conexões de saída e com *workflows* `runs-on: self-hosted` disparados por push em `main` (nunca por *pull request*). O repositório é público, então isso precisa do "sim" do Diego; o ideal é torná-lo privado antes (decisão pendente).
- **Destino provisório:** micro-2 dedicada ao PostgreSQL e micro-1 dedicada à coleta e ao processamento, conforme seção 3. Os parâmetros conservadores propostos para 1 GB de RAM devem ser validados na F1; a configuração definitiva da A1 será dimensionada após testes. A migração posterior da micro-2 para a A1 seguirá ensaio (F3), corte aprovado (F4) e estabilização (F5).

## 5. Plano por fases

Cada fase termina num portão, com o "sim" do Diego no chat.

### F1 – Preparar as VMs (configuração persistente: precisa de aprovação)

Destino inicial: diztudo-micro-2 para o banco. Antes de executar, confirmar acesso SSH autorizado e inventariar o ambiente. Preparar a micro-1 em etapa própria para coleta/processamento, sem comprometer serviços preexistentes nem retomar a classificação pausada.

1. Instalar o PostgreSQL 17 e configurar TLS, `pg_hba`, *firewall*, papéis e os *databases* vazios.
2. Configurar o backup:
   - `pg_dump -Fc` diário de cada *database* às 03:30, enviado ao *Object Storage* da OCI (20 GB gratuitos), com retenção de 7 cópias diárias e 4 semanais;
   - teste automático de restauração uma vez por mês.
3. Opcional, se o Diego quiser perder no máximo minutos em vez de um dia: pgBackRest com WAL contínuo no *Object Storage*.

**Aceite:** o cPanel conecta na VM com `sslmode=require` (repita o padrão do `diag-portas`, só leitura) e um backup completo é restaurado num *database* de teste.

### F2 – Trocar o *driver* para `pdo`, ainda no Neon (deploy: precisa de aprovação)

Um passo único de deploy:

- troca `db.driver` de `neon_http` para `pdo` no `config.php` do servidor, com cópia `config.php.antes-pdo` e conferência de que o resto do arquivo continua igual (padrão do `trocar-central.php`);
- usa as URLs *pooled* do Neon com `sslmode=require`;
- faz testes de fumaça na API, em leitura e escrita.

**Motivo:** isola a mudança de *driver* da mudança de *host*. O `NeonHttpDatabase` tinha a restrição de "leituras antes de escritas dentro da transação"; o PDO não tem.

**Volta:** restaurar `config.php.antes-pdo`.

### F3 – Ensaio (sem parar nada)

1. Na VM, `pg_dump -Fc` de cada base do Neon e `pg_restore` local. Use `--no-owner --no-privileges` e recrie os *grants*.
2. Valide cada base:
   - contagem de linhas de todas as tabelas, comparando Neon com VM;
   - *checksum* das tabelas-chave com `md5(string_agg(... order by pk))`: `questoes`, `questoes_texto`, `classificacoes`, `cadernos` e os 3 gabaritos nas bases; `classificacoes_prontas`, `acervo_arquivos`, `acervo_eventos` e `usuarios` na central;
   - *sequences* (`last_value` maior ou igual ao maior id), índices, *constraints*, *triggers* e extensões.
3. Meça o tempo de cada base para dimensionar a janela de corte.

### F4 – Corte, uma base por vez (cada corte precisa de aprovação)

A ordem começa pela menor: `cebraspe_antigas`, depois `grupo_b`, `fgv`, `fcc`, `cebraspe`, `grupo_a` e, por último, a central.

1. Congelar a escrita:
   - pausar a coleta (`acervo-operarios.yml`, por push que comente o *schedule*) e o cron do servidor;
   - se a API tiver rotas de escrita na base, ligar um modo de manutenção.
2. Fazer o *dump* final, restaurar e validar como na F3.
3. Trocar a URL da base no `config.php` por um passo de deploy, com cópia `config.php.antes-oracle-<base>`.
4. Rodar os testes de fumaça e reabrir a escrita.

**Volta:** restaurar a cópia do `config.php`. O Neon ficou intacto e sem escrita.

### F5 – Estabilização (7 dias)

- Monitorar disco, memória, conexões, backups e erros da API.
- Trocar `SnapshotNeon` (snapshot diário pela API do Neon) pelo backup da VM.
- Desativar o que depende da API do Neon para as bases migradas (`trocar-central.php`).

### F6 – Desligar o Neon

Depois de 30 dias, e só com pedido explícito do Diego.

### F7 – Consolidar as 7 bases numa só (projeto separado, depois da F6)

- **Motivo:** a divisão só existia pelo limite de 1 GB.
- **Problema:** cada base tem a própria numeração. `questoes.id`, `textos_base.id` e `discursivas.id` repetem valores entre bases; `cadernos` usa `arquivo_id`, que é único na central.
- **Método aprovado pelo Diego:**
  1. Criar a tabela única com `id` *identity* e colunas `base` e `id_antigo`.
  2. Inserir base por base, sem o id.
  3. Inserir as tabelas filhas (`questoes_texto`, gabaritos, `classificacoes`) ligando o par (`base`, `id_antigo`) ao id novo. O mesmo vale para `textos_base`.
  4. Validar contagens e órfãos.
- **Antes de começar:** verificar se algo fora das bases guarda o id da questão (estado dos usuários na central, `js/dominio/*`).
- **Código a adaptar:** `RegrasBases`, `BasesService`, `BasesQuestoes` e as cópias de prontas.

## 6. Classificação das questões (contexto)

- A tabela `diztudo.classificacoes_prontas` da central guarda 116.534 classificações por hash (fonte `claude:haiku-5.5`).
  - O servidor copia essas linhas para `diztudo.classificacoes` das bases (`QuestoesRepository::carregadosComProntas`).
  - O `RecargaService` converte as classificações das bases em prontas antes de recarregar.
- A FCC está classificada até o caderno 155999. As outras bancas não começaram.
- A carga está **parada a pedido do Diego**. Os arquivos de trabalho ficaram no ambiente do Claude, não no repositório, e o Codex não precisa deles: as prontas vão junto com a central na migração.
- **Regra do Diego enquanto a central estiver no Neon:** ao chegar a 850 MB, as classificações novas passam a ser gravadas direto nas bases (juntando pelo hash com `diztudo.questoes`), e as prontas já aplicadas saem da central. Depois da migração, o limite deixa de existir.
- **Pendente:** um job de importação de classificações por arquivo (a "opção 3"), a ser escrito só depois que a carga terminar.

## 7. Itens soltos

- **Passo `diag-portas`:** o `.cpanel.yml` ainda tem o passo único (marcas `diag-portas-20261210*`). Ele não roda de novo por causa da marca de concluído e pode ser removido num próximo deploy aprovado. O comando `diag-portas` em `backend/bin/acervo.php` pode ficar como ferramenta.
- **Caderno 155509 (FCC):** a extração gravou o gabarito como se fossem 10 questões.
- **Documentos de apoio:** `docs/passagem.md` (estado geral) e `docs/backlog.md`.

## 8. Pendências do Diego

1. Manter a conta gratuita; qualquer conversão para *Pay As You Go* depende de decisão posterior explícita.
2. Informar onde está a chave privada SSH de `infra/oracle/diztudo-bd.pub`.
3. Decidir se o repositório vira privado antes do *runner* autohospedado.
4. F1 na micro-2 aprovada e aplicada em 11/12/2026, com a remoção do kdump (documento de acesso, seção 6). Teste de conexão a partir do cPanel aprovado e concluído (7/7 bases com TLS, só leitura). F2 aplicada em 11/12/2026 (commit 7972eaa, CT0268): a API usa o *driver* `pdo`, ainda no Neon, com testes de fumaça na central, nas 6 bases e na API web; volta por `config.php.antes-pdo`. F3 concluída em 11/12/2026 (commit 327e74c, execução 48866239081, CT0269): ensaio de carga com *snapshot* exportado no Neon, `pg_dump`/`pg_restore` em transação única e comparação de contagem e md5 de todas as tabelas, esquema, sequências e permissões; 7/7 bases idênticas, 4,55 milhões de linhas em 17 min (central em 4,4 min). Os dados do ensaio ficam na micro-2; na F4 cada base é esvaziada e recarregada no corte (o script limpa só base cujo conteúdo é todo do `dono_<base>`). Atenção ao tráfego do Neon (5 GB por projeto por mês; o central já passava de 2,6 GB em 11/12). A micro-1 foi recriada do zero em 11 e 12/12/2026 (CT0270), por decisão do Diego no chat ("Recriar do zero"), porque a chave da antiga *Systems* não existia mais e o agente da Oracle não respondia: VM antiga apagada com o disco na execução [48882546227](https://github.com/dkovags/DizTudo/actions/runs/48882546227), backup completo `diztudo-micro-1-pre-resize-20261211` preservado; nova criada na execução [48897177327](https://github.com/dkovags/DizTudo/actions/runs/48897177327) (filtro `PROVISIONAR_ALVOS`, 50b1bb0) e conferida na [48903199603](https://github.com/dkovags/DizTudo/actions/runs/48903199603): Oracle Linux 9.8, 50 GB, mesma sub-rede da micro-2, login `opc` com a chave `diztudo-bd` e sudo, sem PHP, `pdftotext`, git nem cliente PostgreSQL. Etapa 3 aprovada pelo Diego no chat e concluída em 12/12/2026 (CT0271, execução [48937618763](https://github.com/dkovags/DizTudo/actions/runs/48937618763)): na micro-1, swap extra de 2 GB, kdump desligado com reinício, PHP 8.3 CLI com as extensões do backend (menos `sodium`, que exige EPEL), `pdftotext`, git, `psql` 17 e usuário de serviço `diztudo` sem login; na micro-2, NSG `diztudo-pg-micro1` (só TCP 5432 do IP privado da micro-1), regra do `firewalld` e `hostssl` com SCRAM para o mesmo IP. Da micro-1 a micro-2 responde com TLSv1.3, exige senha e recusa conexão sem TLS. As duas micros travaram por falta de memória causada pelo `dnf-makecache` automático (a micro-2 ficou sem responder de cerca de 23h35 UTC de 11/12 até a madrugada de 12/12 e voltou sozinha); desligar o `dnf-makecache.timer` depende de aprovação. Falta, com aprovação, os cortes da F4. Cortes ainda não foram realizados.

## Acesso às VMs e instalação do PostgreSQL

O diagnóstico F1 falhou por falta de acesso (Cloud Agent sem resposta, chave privada ausente). Siga `docs/migracao-oracle-acesso-instalacao.md` (caminhos A, B e C, e os cuidados da instalação).
