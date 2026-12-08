# Backlog do DizTudo

> **Este arquivo não é mais atualizado (congelado em 06/12/2026, 23h20).** A fonte oficial do backlog passou a ser a
> área restrita do portal: kovags.com/portal/#restrito/backlog (card "Backlog"), com identificador único por item
> (PD0001 pendência, PR0001 preocupação, SG0001 sugestão, ER0001 erro).
>
> Para as sessões do Claude: leia e grave pelo MCP do Neon, projeto `ancient-glade-79142947`, banco `portal`, tabela
> `admin.backlog` (colunas `item`, `prioridade`, `situacao`, `quem`, `area`, `tipo`, `detalhes`; valores aceitos:
> prioridade Alta/Média/Baixa/Por último, situação A fazer/Em andamento/Aguardando Diego/Feito, quem Claude/Diego, tipo
> Pendência/Preocupação/Sugestão/Erro). Na inclusão, não informe `codigo`: o banco dá o próximo da série do tipo. Ao
> alterar, some 1 em `versao` e grave `atualizado_em = now()`. Cite os itens pelo código.
>
> **Contexto entre sessões:** antes de começar, leia `admin.backlog_contexto` (mesmo banco; `where vigente`): regras,
> ambiente, procedimentos, decisões e estado de cada frente, com código CT, sessão, commit e situação da implantação.
> Ao terminar cada mudança, registre ali um CT novo (implantacao = pendente) e, depois de conferir a implantação,
> marque implantado/aplicado com `implantado_em` e `conferido_por`. Instrução superada: `vigente = false`.

Atualizado em 06/12/2026, 23h05 (Brasília). Versão editável: planilha "Backlog DizTudo" (https://claude.ai/artifact/QKbXfzcnWakcQmRF5V1mwM).

Legenda: **Prioridade** alta, média ou baixa · **Situação** a fazer, em andamento, aguardando Diego ou feito · **Tipo** pendência, preocupação ou sugestão.

## Prioridade alta

| Item | Situação | Quem | Área | Tipo | Detalhes |
|---|---|---|---|---|---|
| Implantar a correção do backup no Drive (commits 72e1a85 e c8fa91c) | Aguardando Diego | Diego | Backup | Pendência | O envio único dava "sem resposta" mesmo dando certo, e as cópias do banco, do código e do config.php se repetiam a cada 10 minutos. O snapshot também era tentado de novo a cada rodada. |
| Conferir a cópia completa do banco no Drive (central e 6 bases) | A fazer | Claude | Backup | Pendência | Depois da implantação: conferir `diztudo.backup_execucoes` e as pastas `Backups/Banco/6h` e `Diarias` no Drive. |
| Apagar a cópia aberta de `acervo_armazenamentos` no Drive | Aguardando Diego | Diego | Segurança | Preocupação | Arquivo `DizTudo/Backups/Banco/6h/18h/central/acervo_armazenamentos.csv.gz` saiu sem cifra (tem chaves S3). As próximas cópias vão cifradas. |
| Limpeza do banco central e virada para documentos e filas | Aguardando Diego | Diego | Banco | Pendência | Textos já estão 100% no armazenamento. Precisa de autorização explícita: migração 020, junção da branch `documentos-filas`, apagar `texto`/`texto_gz`, `vacuum full` e remover colunas antigas. Banco deve cair de ~510 MB para dezenas. |
| Tempo de espera maior na extração dos editais | A fazer | Claude | Editais | Preocupação | 3 de 11 editais falharam com "a IA não respondeu" (resposta longa). Ritmo atual: ~6 editais por hora. |
| Classificação de questões com fatia de tempo própria | A fazer | Claude | Questões | Sugestão | Hoje só roda quando a fila de PDFs da banca esvazia; o piloto (FGV e Cebraspe) segue sem cadernos. |
| Trocar as credenciais expostas no chat | Aguardando Diego | Diego | Segurança | Preocupação | Chave da API do Neon, banco central e bases, Gemini, chaves S3, Dropbox, login do Google e segredo do cliente do Drive. Fazer depois que tudo estiver estável. |
| Incidência por concurso agrupado, não por evento | Feito (06/12) | Claude | Banco | Preocupação | `acervo_incidencia` e `mv_incidencia_ano` contam por `evento_id`; no agregador cada evento é um cargo, então um concurso com 10 cargos conta 10 vezes. Passar a contar por `concurso_id`, como as famílias. |
| Preencher o cargo de cada caderno (`cadernos.cargo_id`) | Feito (06/12) | Claude | Questões | Pendência | A coluna existe nas bases e `RegrasOrgaos::cargoDoCaderno` está pronta, mas a classificação não chama. Sem isso não há incidência por cargo. |

## Prioridade média

| Item | Situação | Quem | Área | Tipo | Detalhes |
|---|---|---|---|---|---|
| Atualizar o relatório horário depois da virada | A fazer | Claude | Monitoramento | Pendência | O agendamento `trig_01UfwvCBJifKu4NTjGNgB67t` lê colunas de `acervo_arquivos` que vão mudar. Incluir também o histórico de backups. |
| Conferir os primeiros cadernos e ajustar o limiar das famílias (0,55) | A fazer | Claude | Questões | Pendência | Depende da classificação começar. |
| Conferência periódica central × bases | A fazer | Claude | Banco | Sugestão | Relatório sem correção automática: cadernos sem questões na base, famílias órfãs, incidência que não bate. |
| Conferir o snapshot diário do Neon às 15h | A fazer | Claude | Backup | Pendência | Plano guarda 1 snapshot por projeto; o servidor cria às 15h com validade até 14h59 do dia seguinte. |
| Restauração de teste mensal numa branch do Neon | A fazer | Claude | Backup | Sugestão | Prova que a cópia do Drive restaura de verdade. |
| Incluir os textos extraídos (.txt.gz) no backup do Drive | Aguardando Diego | Diego | Backup | Sugestão | Hoje os textos só existem no armazenamento do Neon; dá para refazer a partir dos PDFs, mas leva dias. São ~20 mil arquivos pequenos. |
| Encerrar o backup no Dropbox | Aguardando Diego | Diego | Backup | Sugestão | Quando o Drive estiver completo e conferido. Enquanto os dois rodam, cada um usa metade do tempo. |
| Credenciais S3 fora da tabela `acervo_armazenamentos` | A fazer | Claude | Segurança | Preocupação | Levar para o config.php ou restringir a leitura da coluna. |
| Incidência por órgão e por cargo na tela | Em andamento | Claude | Interface | Sugestão | Views criadas em 06/12 (migração 028): `mv_incidencia_orgao`, `mv_incidencia_cargo`, `mv_edital_disciplinas` e `mv_edital_assuntos`. Falta a tela e as rotas da API que as leem. |
| Usar a incidência no plano de estudos | A fazer | Claude | Interface | Sugestão | |
| Estender os assuntos a outras disciplinas e bancas | A fazer | Claude | Questões | Sugestão | Hoje só português, constitucional e administrativo têm assuntos; agora é por linhas na tabela `assuntos`. |
| Testes automáticos no GitHub (CI) | A fazer | Claude | Qualidade | Sugestão | Rodar os testes de unidade e integração a cada commit. |
| Ligar o edital ao concurso agrupado (`edital_cargos.concurso_id`) | Feito (06/12) | Claude | Banco | Sugestão | Hoje `edital_cargos` aponta só para `evento_id`; com `concurso_id`, edital, cargos e provas do mesmo concurso ficam juntos. |
| Levar a data da prova para o concurso (`concursos.data_prova`) | Feito (06/12) | Claude | Banco | Sugestão | A extração dos editais já grava `data_prova` em `edital_extracoes`. Resolve também o item de data de aplicação. |
| Retificações, mudanças de data e data da prova sem IA | Feito (08/12) | Claude | Coleta | Erro | Migração 046. Retificações do Edital nº 1 no Cebraspe (sem a palavra "abertura") e publicações que mudam ou informam a data das provas (todas as bancas) viram `edital_retificacao`, com PDF e texto. A manutenção lê a data no cronograma do edital de abertura e nas retificações (`edital_datas`, `RegrasEdital::dataProvaCronograma`) e o concurso fica com a data do documento publicado por último. |
| `acervo_arquivos` ligado a `acervo_eventos.id` com chave estrangeira | A fazer | Claude | Banco | Sugestão | Hoje a ligação é por banca + código (texto). Usar `evento_id` e o `id` como chave principal de `acervo_eventos`. Fazer junto com a virada de documentos e filas. |
| Papel só de leitura para relatórios e consultas | A fazer | Claude | Segurança | Sugestão | Hoje tudo usa `diztudo_api`, que também grava. O relatório horário e as consultas de conferência usariam o papel de leitura. |
| OCR dos PDFs digitalizados | A fazer | Claude | Coleta | Sugestão | ~650 PDFs sem texto (imagem), 529 deles provas antigas da FCC, 49 da Fundatec. A hospedagem não aguenta OCR em volume; rodar nos operários do GitHub Actions. |
| Índice em `acervo_arquivos.url` | Feito (06/12, migração 027) | Claude | Banco | Preocupação | O reaproveitamento de PDF repetido procura por `url` sem índice: varre as ~95 mil linhas a cada arquivo novo. Some quando a tabela `documentos` (por sha256) entrar. |

## Prioridade baixa

| Item | Situação | Quem | Área | Tipo | Detalhes |
|---|---|---|---|---|---|
| Tirar o login do portal do projeto Voos no Google Cloud | Aguardando Diego | Diego | Segurança | Sugestão | O login usa um projeto de outra finalidade; mover para o projeto DizTudo junto com a troca de credenciais. |
| Apagar a branch de ensaio `teste-migracao-020` | Aguardando Diego | Diego | Banco | Pendência | Projeto central no Neon; só com autorização. |
| Filtro de bloco de conhecimento na tela de incidência | A fazer | Claude | Interface | Sugestão | A API já aceita `?bloco=`. |
| Versão da taxonomia em cada classificação e data de aplicação da prova | Feito (06/12) | Claude | Questões | Sugestão | |
| Busca de questões parecidas em lote | A fazer | Claude | Questões | Sugestão | Se a classificação ficar lenta. |
| UFG pelo site do Instituto Verbena | A fazer | Claude | Coleta | Pendência | Hoje a UFG vem só do agregador. |
| Cofre de senhas (Bitwarden) | Aguardando Diego | Diego | Segurança | Sugestão | Para guardar a chave privada do config.php e as credenciais. |
| Limpar o que sobrou do SplitApp no projeto `diztudo` | Aguardando Diego | Diego | Banco | Pendência | Schema `splitapp`, papel `splitapp_api` e extensão `dblink`. Só com pedido explícito. |
| Tirar a cópia dos tópicos em JSON (`edital_conteudos.topicos`) | A fazer | Claude | Banco | Sugestão | Os tópicos ficam também em `edital_topicos`. Apagar o JSON depois que a tela ler a tabela nova. |
| Renomear `edital_blocos.cargo_id` para `edital_cargo_id` | A fazer | Claude | Banco | Sugestão | Hoje `cargo_id` em `edital_blocos` aponta para `edital_cargos`, e em `edital_cargos` aponta para `cargos`. |
| Datas de criação e alteração nas tabelas que não têm | A fazer | Claude | Banco | Sugestão | Ajudam a auditoria e permitiriam um backup diferencial de verdade no futuro. |
| Apagar as tabelas antigas e vazias do banco central | Aguardando Diego | Diego | Banco | Pendência | `acervo_questoes`, `acervo_itens` e `acervo_bases`, sem uso desde a separação das bases. Precisa de autorização. |
| Limpeza periódica do histórico de backups | A fazer | Claude | Banco | Sugestão | Apagar de `backup_execucoes` o que tiver mais de 90 dias, pela manutenção. |
| Revisão dos órgãos agrupados pelos apelidos | A fazer | Claude | Banco | Pendência | Conferir uma amostra das junções de órgãos e concursos e corrigir as erradas com `OrgaosRepository::mesclar`. |
| Investigar as falhas do extrator no Iades | A fazer | Claude | Coleta | Pendência | 56 PDFs com "extração falhou" sem mensagem (mais 7 da UFG e 6 da FCC). Ver uma amostra: corrompido, protegido ou formato que o pdftotext não lê. |
| Remover o índice duplicado `acervo_arquivos_evento` | Feito (06/12, migração 027) | Claude | Banco | Sugestão | (banca, evento) já é o começo do índice único (banca, evento, nome_arquivo). Fazer junto com a virada. |
| Índices nas chaves estrangeiras sem índice | Feito (06/12, migração 027) | Claude | Banco | Sugestão | `edital_cargos.cargo_id` e `edital_conteudos.disciplina` (`acervo_itens.base_id` some com as tabelas antigas). |
| Restrições de valores nas colunas de situação | Feito (06/12, migração 027) | Claude | Banco | Sugestão | `status`, `pdf_status` e `questoes_status` de `acervo_arquivos` aceitam qualquer texto. Resolve-se com as filas (situação com CHECK) na virada. |

## Por último

| Item | Situação | Quem | Área | Tipo | Detalhes |
|---|---|---|---|---|---|
| Tornar o repositório do GitHub privado | A fazer | Claude | Segurança | Sugestão | Só quando os operários do GitHub Actions não forem mais necessários (privado tem 2.000 min/mês; eles usam ~3.600 min/dia). Antes: levar a interface para o cPanel (diztudo.kovags.com servido pela hospedagem, sem GitHub Pages) e configurar chave de implantação no cPanel. Histórico do Git conferido em 06/12: sem segredos. |
