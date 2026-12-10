# Radar DizTudo — validação no projeto central

## Configuração vigente — 09/12/2026 (PD0026)
- Destino exclusivo de teste: Neon `diztudo-central` (`lively-cherry-46934510`), branch `radar-validacao` (`br-sparkling-block-b6rtead8`), banco `neondb`, schema `radar`.
- Instalação: aplicar somente `004_schema_central.sql` como dono, com papel `diztudo_api` existente. As migrações 001–003 abaixo são históricas; não aplicá-las na nova base. A 004 é independente, repetível e não move nem apaga tabelas antigas. Não executar em main/produção sem homologação.
- As consultas dos coletores e API usam `radar.*`; a rota HTTP permanece `/radar`. Chaves MGI compatíveis com a reconstrução: ano explícito da aba + hash de órgão/ato, versão por SHA da planilha e identidade. Não somar vagas de atos/versões repetidas.
- Reconstrução inicial: 73 certames, 84 atos, 190 cargos, 157 referências; 8 originais em staging (1.075.263 bytes), hashes válidos e nenhum documento armazenado órfão. Contagens são referência, não reconciliação individual. Referências de portais vindas de lotes e histórico requerem revalidação; autorizações antigas não significam concursos abertos.
- Pendente: conciliar lacunas, confirmar referências oficiais, testar API autenticada e interface, configurar armazenamento definitivo e integrar conteúdo programático à taxonomia. Não ativar cron da aplicação nem promover dados até homologação. A automação de pesquisa usa exclusivamente a branch de validação.

## Histórico do MVP e instruções anteriores (não aplicar à nova base sem adaptação)

Branch separada; não publicar sem validação. Nenhuma IA é chamada.

## Instalação em ambiente de testes
1. Criar banco/branch de teste e aplicar `backend/migrations/radar/001_radar.sql` como dono, com papel diztudo_api existente.
2. Provisionar bucket privado exclusivo para o Radar (S3 compatível, Neon Object Storage). Adicionar ao config.php real, fora do Git:
```php
'armazenamento_radar' => [
    'endpoint' => 'https://ENDPOINT',
    'regiao' => 'us-east-1',
    'chave' => 'CHAVE',
    'segredo' => 'SEGREDO',
    'bucket' => 'radar',
],
```
3. Em backend, rodar `php bin/radar.php contrato AAAA-MM-DD AAAA-MM-DD` e `php bin/radar.php compra AAAA-MM-DD AAAA-MM-DD 8` (dispensa; 9 inexigibilidade). Períodos curtos; repetir para retentativas. Não ativar cron antes de medir tempo, taxa de erro e volume.
4. Abrir a aba Radar na interface conectada à API de testes. Conferir documento baixado contra hash e fonte original.
5. Depois de teste integrado, configurar cron diário de contratos e contratações com janela sobreposta. Histórico inicial por mês, com limite de espaço monitorado.

## Escopo efetivamente implementado
- Consulta paginada de publicações PNCP, filtro textual de concursos, vinculação contrato-compra apenas mediante identificador PNCP, dados brutos versionados.
- Anexos PDF armazenados por SHA-256 e conferidos por leitura. Histórico de versões preservado no banco; metadados de falhas; tamanho máximo de 30 MiB por arquivo; outros formatos ainda pendentes.
- Cargos identificados heuristicamente no objeto e texto de PDF (pdftotext). São candidatos a validar; não inferir vagas, salário, escolaridade ou especialidade não explícitos. Colunas previstas no esquema para curadoria futura.
- API autenticada e aba de pesquisa por órgão, fornecedor, cargo e especialidade, detalhe por ato e download da cópia.
- O fornecedor do contrato é mostrado como fornecedor, não como banca confirmada automaticamente.

## Próximos itens / lacunas
- Coletor INLabs DOU (XML e PDF), MGI, diários estaduais/municipais/judiciais, PCA e portais; cobertura PNCP não equivale a cobertura nacional de concursos.
- Revisão de atos de autorização, comissão, suspensão, revogação, edital; conciliação de certames de fontes diferentes e validação humana. Não assumir que contratação publicada significa edital iminente.
- Extração estruturada de cargos, áreas, especialidades, vagas, localidade, escolaridade, salário, jornada e evidências por campo e página; OCR para PDFs digitalizados; guardar texto extraído.
- Exibição e download de versões anteriores e formatos oficiais não PDF; retentativas e checkpoint independentes, controle de quotas e observabilidade.
- Testar PHP e JS, migração em PostgreSQL isolado, API PNCP real (campos e formatos), credenciais S3, fluxo ponta a ponta e permissões de acesso. Não testado em produção.
- Não registrar resultados/listas de candidatos desnecessários; verificar tratamento de dados pessoais e políticas de uso das fontes.
- Fontes: https://pncp.gov.br/api/consulta/swagger-ui/index.html e https://pncp.gov.br/manual/pt-br/latest/ .


## Etapa 2 — INLabs e validação de esquema (07/12/2026)
- A migração 001 foi aplicada com sucesso no projeto Neon diztudo, branch isolada radar-validacao (br-long-tooth-b68beb2b); as seis tabelas foram verificadas. Não aplicada em main.
- Importador de arquivos XML/ZIP do INLabs: `php bin/radar-inlabs.php --dry-run arquivo.zip` para triagem sem banco nem S3; remover --dry-run apenas no ambiente configurado para testes.
- Obter os arquivos pelo portal https://inlabs.in.gov.br/ ou pelo coletor oficial https://github.com/Imprensa-Nacional/inlabs . O portal mantém aproximadamente quatro meses; a coleta retrospectiva anterior exige outras fontes. Login/download automático ainda não integrado.
- Requisitos PHP adicionais: DOM, ZipArchive, mbstring. O XML original é preservado no bucket privado com SHA-256; a API retorna o formato original. XML não é o PDF certificado do DOU; associação e persistência do PDF oficial ainda pendentes.
- Classificação conservadora de autorizações, comissões, contratações e suspensões/revogações como candidatos a curadoria. Não fundir atos por nome de órgão; órgão publicador não necessariamente é o beneficiário do concurso. Cargos heurísticos permanecem a validar.
- MGI: fonte oficial localizada em https://www.gov.br/gestao/pt-br/acesso-a-informacao/servidores/concursos-publicos/autorizacoes-e-provimentos e https://www.gov.br/servidor/pt-br/acesso-a-informacao/gestao-de-pessoas/concursos-publicos-e-provimento-de-pessoal/processos-seletivos-em-numeros . Importação XLSX ainda pendente; distinguir autorização de concurso, provimento e provimento adicional.
- Não ativar cron/produção sem provisionar armazenamento, testar acesso real e validar a recuperação de bytes pela API. Ambiente de execução desta etapa não resolveu DNS do PNCP e não dispõe de extensões PHP necessárias para o teste integrado.


## Etapa 3 — MGI, armazenamento e versões
- Bucket privado `radar` criado no projeto existente `diztudo-arquivos` (divine-tree-29820369), branch isolada `radar-storage-validacao` (br-royal-bar-bcefuqxo), região aws-us-east-1. O projeto central em aws-sa-east-1 não suporta Object Storage. Configuração S3 do ambiente de teste ainda necessária; não registrar credenciais no Git.
- MGI: layout A:H conforme descrição oficial https://www.gov.br/gestao/pt-br/acesso-a-informacao/servidores/concursos-publicos/autorizacoes-e-provimentos . Fontes anuais de 2024, 2025 e 2026. A tabela de 2026 disponível na página é datada de 02/07/2026, não cobre necessariamente todo o ano.
- Instalar openpyxl no Python 3.11+: `python3 -m pip install 'openpyxl==3.1.5'`. Rodar `python3 bin/radar_mgi_download.py --dry-run URL_OFICIAL_XLSX` ou `php bin/radar-mgi.php --dry-run arquivo.xlsx URL_OFICIAL_XLSX`. Exemplo de origem: https://www.gov.br/gestao/pt-br/acesso-a-informacao/servidores/concursos-publicos/arquivos-autorizacoes/autorizacoes02julho2026.xlsx/view .
- Remover --dry-run somente após configurar banco e bucket de teste. O importador preserva XLSX integral, SHA-256, identificação de aba e linha, órgão, cargo, escolaridade, vagas e ato. Somente tipos explícitos de autorização de concurso; provimentos e contratações temporárias não entram. Nenhum cargo é inferido. Origem e vigência ainda precisam de curadoria; não pressupor que edital não tenha sido publicado.
- API de detalhe inclui versões de documentos; GET /radar/documentos/{id}?sha256=HASH recupera versão específica. Aceita XML, PDF e XLSX com verificação de integridade. Interface de seleção de versões ainda pendente.
- Testes sintéticos em backend/tests/test_radar_mgi.py e workflow radar-validation.yml, sem credenciais. Ainda não confirmados neste ambiente.
- DNS externo indisponível no ambiente atual: não houve download real da planilha MGI nem teste de PUT/GET S3. A criação do bucket foi confirmada; a coleta real, conferência do layout efetivo, associação das portarias e integração ponta a ponta continuam pendentes.


## Primeira carga real MGI — 07/12/2026
- GitHub Actions run 47771424507 / artifact 16039110706: três XLSX originais (2024, 2025, 2026), manifesto e extração JSON. Total 107251 bytes originais, 182 registros brutos.
- Layout efetivo A:I: G=links DOU, H=área governamental, I=tipo de autorização. Cargos separados por linhas; se vagas agregadas, cada cargo fica sem vagas individuais e o total consta da evidência. Não somar totais repetidos. Datas não explícitas ficam nulas.
- Branch Neon radar-validacao: 56 registros de certame/ato MGI, 56 referências documentais, 168 registros de cargos distintos (14 duplicados exatos eliminados), três originais com SHA-256 conferido no banco. Registros ainda sujeitos à curadoria; não são 56 concursos necessariamente ativos/pré-edital.
- Armazenamento transitório no PostgreSQL de testes: tabela diztudo.radar_staging_originais, com original bytea (limite 1 MiB), manifesto e linhas JSONB; CHECK de SHA-256. O endpoint de download reconhece db-stage/sha256/<sha>.xlsx apenas para os registros de staging. Bucket definitivo ainda vazio; DNS externo indisponível neste ambiente.
- Transferência para o bucket e conferência do hash de retorno necessárias antes de publicar; trocar referências de armazenamento somente após validação. Não promover staging nem dados históricos sem curadoria.
- A execução pontual de staging (47771706721) exportou exclusivamente arquivos públicos e registros MGI já baixados, sem credenciais. Não é fluxo regular de produção.
- Pendentes: download das portarias DOU vinculadas, PNCP histórico, identificação de editais já publicados, teste ponta a ponta do endpoint autenticado e configuração S3.

## Segunda carga — 07/12/2026
- 31 URLs distintas DOU vinculadas a 56 atos MGI; 55 datas de assinatura extraídas do título e mantidas em conteudo.data_ato, sem confundir com publicação.
- Run 47773252438: 31 HTTP 404 DOU, três HTTP 503 PNCP (contratos, dispensa, inexigibilidade; piloto de 01/12/2026). Nenhum novo arquivo obtido; não contabilizar como sucesso de coleta.
- Run 47773577847: duas tentativas de PDF da Biblioteca Digital MGI retornaram HTTP 403. Não contornar bloqueios. Manifestos disponíveis nos artefatos dos workflows.
- Inclusão curada em staging de autorizações BCB e RFB com 5 cargos e 316 vagas (fonte oficial MGI), resolução BCB 583 e banca FGV para Auditor/Técnico, conforme portal BCB. Links de evidência presentes, originais ainda pendentes; não afirmar contratação assinada.
- Decreto 13.176 registra publicação de editais IBAMA, ICMBio e SUSEP; atos de edital publicado incluídos, preservando histórico. Aplicar filtro de situação na interface ainda pendente.
- Nenhuma alteração em produção, bucket definitivo ainda não recebeu arquivos.

## Terceira carga — RFB e situação de certames (07/12/2026)
- Run 47774523331 / artifact 16038733788: quatro PDFs originais do portal da RFB (Portarias Sucor 56 e 57/2026, conteúdos programáticos provisórios para Auditor-Fiscal retificado e Analista-Tributário). 712877 bytes; todos persistidos no staging PostgreSQL de validação e vinculados aos atos, com SHA-256 verificado.
- RFB: atos de levantamento de mercado, comissão, GT, autorização de contratação direta FGV e conteúdo provisório adicionados. Não confundir autorização da contratação com contrato assinado. CGU: edital publicado em 09/10/2026 conforme portal institucional.
- Migração 002_situacao.sql aplicada apenas em radar-validacao: 4 editais publicados, 3 indícios pré-edital recentes, 51 situações a verificar. A janela de 180 dias é uma heurística e não confirma que não existe edital; atos terminais prevalecem conservadoramente até curadoria. API aceita filtro situacao e retorna última evidência; atualização visual ainda pendente.
- Acumulado: 58 registros de certame, 69 atos, 173 cargos, 129 referências documentais e 7 originais íntegros (820128 bytes). Produção intacta; Object Storage ainda não recebeu arquivos. A API de staging passou a reconhecer PDF e XLSX, mas teste HTTP autenticado ainda pendente.

## Identidade Radar DizTudo e interface — 07/12/2026
- Nome público definido pelo proprietário: Radar DizTudo. Mantidos nomes técnicos, rotas e branch para compatibilidade. Interface com filtro padrão de indícios recentes pré-edital, opção todos os registros, status, última evidência, escolaridade/lotação/remuneração e download de versões documentais anteriores. Indícios não certificam ausência de edital.
- ANPD: registrado ato de seleção Cebraspe (comunicado 16/11) e assinatura do contrato 00011/2026 em 01/12, publicado no PNCP em 02/12, identificador 44365866000171-2-000029/2026. Cargo, 50 vagas e 150 CR registrados com evidência por ato, sem duplicar a contagem de vagas como novos postos. PDF original ainda não confirmado; workflow radar-anpd-contrato.yml tenta download por identificador exato.
- CI inclui verificação de sintaxe JS. Produção não alterada; armazenamento definitivo e teste HTTP integrado pendentes. Registros de cargos são evidências de atos, não necessariamente cargos únicos.

- Resultado da consulta direcionada ANPD: run 47775310507, artefato 16039857867; PDF contratual de 255135 bytes baixado do PNCP. Run 47775421953 transferiu original ao staging; SHA-256 7ace38d42f09a79c7c774d7ab4e826247a61f45e9468762b19065b513ccd6dc4 validado no banco e vínculo ao ato criado. Total acumulado 58 certames, 71 atos, 174 registros de cargos, 133 referências, 8 originais íntegros, 1075263 bytes. Não equivale à recuperação da consulta massiva PNCP. Object Storage definitivo e implantação continuam pendentes.

## Carga nacional — lote de 07/12/2026
- 71 certames, 85 atos, 191 registros de cargos, 159 referências documentais e 8 originais no staging anterior.
- Lote nacional curado: lote-nacional-2026-12-07.json; workflow radar-nacional.yml, run 47777050146, artefato 16041266398. 21 URLs, 19 downloads (9 PDFs e 10 HTML), 2 falhas (Guaraci, respostas não PDF). Todos os 19 hashes e tamanhos foram conferidos após baixar o ZIP; total 10372621 bytes, dos quais 8652266 em PDF.
- Migração 003_lotes_remotos.sql aplicada apenas em radar-validacao. 24 vínculos de downloads temporários e 2 falhas; 19 arquivos físicos, com compartilhamento de algumas fontes. Retenção do artefato de 30 dias. Não contar como armazenados no acervo até copiar e conferir o armazenamento.
- Importador radar-nacional-importar.php: extrair o ZIP em diretório local confiável e executar php bin/radar-nacional-importar.php DIRETORIO --dry-run, depois sem --dry-run apenas com configuração S3 do ambiente de validação. Verifica hash, formato e URL/ato previamente registrados; grava PDF e versões somente após verificar leitura S3. HTML permanece material de curadoria, não PDF oficial.
- DNS do ambiente atual continua indisponível para o endpoint de Object Storage; transferência S3 não executada. Não inserir segredos ou URLs assinadas no Git. Produção não alterada.
