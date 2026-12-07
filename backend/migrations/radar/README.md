# Radar de Concursos — MVP experimental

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
