# API do DizTudo (PHP)

Mesmo padrão da API do SplitApp: PHP 8.1 ou superior, sem *framework* e sem dependências de produção. Extensões:
`curl`, `json`, `mbstring` e, para o driver `pdo`, `pdo_pgsql`. A interface fica no GitHub Pages
(`diztudo.kovags.com`) e fala só com esta API (`kovags.com/api/diztudo`), que é a única a acessar o banco
e a IA.

```
backend/
├── public/index.php        front controller (único arquivo exposto)
├── .htaccess               manda tudo para public/index.php
├── config/                 config.example.php (o config.php real fica fora do Git, permissão 600)
├── src/
│   ├── App.php             monta as camadas, as rotas, CORS, CSRF e os erros em JSON
│   ├── Http/               Request, Response, Router, Cookies, HttpException
│   ├── Controller/         AuthController, EstadoController, IaController
│   ├── Application/        AutenticacaoService, EstadoService, IaService, Contexto, Config
│   ├── Domain/             RegrasEstado (forma e limites do documento de estudo), RegrasIa
│   ├── Repository/         Usuario, Sessao, Estado, UsoIa (schema diztudo)
│   └── Infra/              Db (PDO e HTTP do Neon), Google (OAuth com PKCE), Ia (interface), Gemini e Anthropic
├── migrations/             001 tabelas, 002 leitura do estado antigo, 003 papel da API
├── bin/migrar.php          aplica uma migração
└── tests/                  rodar.php (regras), integracao.php (API inteira num Postgres local)
```

## Rotas

| Rota | O que faz |
|---|---|
| `GET /saude`, `GET /versao` | conferência da publicação |
| `GET /auth/google?volta=` → `GET /auth/google/retorno` | login Google (state + PKCE); cria a sessão em cookie HttpOnly |
| `POST /auth/dev {email}` | login sem Google, só com `ambiente = dev` |
| `POST /auth/sair` | encerra a sessão |
| `GET /eu` | quem entrou e se a IA está ligada |
| `GET /auth/registro` | ID token do Google, uma única vez, para o registro de acessos do portal |
| `GET /estado` | dados e provas do usuário |
| `PUT /estado/dados`, `PUT /estado/provas` | grava, depois de conferir forma e limites (422 se não passar) |
| `POST /ia {prompt, json?}` | pedido à IA com a chave do servidor e limite diário por usuário |

Escritas exigem a origem do app e o cabeçalho `X-DizTudo: 1` (proteção contra CSRF). Quem tem acesso: o dono
(`app.dono_email`) e os e-mails da tabela `diztudo.autorizados`; retirar o e-mail da tabela derruba a sessão.

O plano de estudos continua sendo calculado no navegador (`js/dominio`), porque é pessoal e precisa responder na hora;
o servidor guarda o documento e garante que ele tem a forma esperada.

## Acervo de provas (Cebraspe, FGV e FCC)

`bin/acervo.php` copia o catálogo oficial da Cebraspe (concursos, provas, gabaritos e editais, pela API pública do site) para
`diztudo.acervo_eventos` e `diztudo.acervo_arquivos`, e extrai aos poucos o texto dos cadernos de prova objetiva, dos
gabaritos e dos editais de abertura (com as retificações) (`pdftotext -raw` do Xpdf 4.06, que a tarefa `manutencao`
instala em `~/bin/pdftotext` conferindo as somas SHA-256 do pacote oficial e do binário; sem ele, o pdf.js no Node;
`php bin/acervo.php pdftotext` instala na hora e mostra o extrator em uso). Todos os PDFs também são copiados para o armazenamento de objetos do Neon (projeto
`diztudo-arquivos`, região us-east-1, bucket `provas`, chave `cebraspe/<concurso>/<arquivo>`; até 4,7 GB, o limite
gratuito é 5 GB). Só se baixa de `cdn.cebraspe.org.br`.
Roda pelo cron do cPanel: `php bin/acervo.php trabalhar` (catálogo uma vez por dia; extração do que couber).
FGV: o catálogo vem do portal `conhecimento.fgv.br/concursos` (páginas do concurso e de cada edital); da prova objetiva
guarda-se o tipo 1 (os outros tipos repetem as mesmas questões e ficam só no catálogo); PDFs no projeto do Neon
`diztudo-arquivos-fgv` (`armazenamento_fgv`). FCC: a banca não publica provas e gabaritos (ficam no portal do candidato, com login) e o robots.txt do site dela e do
PCI Concursos proíbe baixar PDFs; por isso a FCC vem do agregador Estude Grátis, cujo robots.txt libera os arquivos públicos.
Cada prova do agregador é um "evento"; editais repetidos entre provas são guardados uma vez só. PDFs no projeto
`diztudo-arquivos-fcc` (`armazenamento_fcc`). Resultados, convocações e demais editais ficam só no catálogo (com o endereço oficial): trazem dados pessoais de
candidatos e não servem ao estudo. Outros comandos: `sondar`, `catalogo`, `extrair N`, `resumo`.

## Questões por banca (bases separadas)

As questões ficam em bases próprias, cada uma num projeto do Neon (1 GB cada): `cebraspe` (últimos 10 anos),
`cebraspe_antigas`, `fcc`, `fgv`, `grupo_a` (Vunesp, Cesgranrio, IBFC, Quadrix, Consulplan) e `grupo_b` (Funrio e bancas
novas). O registro está em `diztudo.questoes_bases` (migração 014) e as conexões em `questoes_bases` no `config.php`;
base sem conexão fica de fora. As tabelas de cada base vêm de `migrations/bancas/` (`php bin/migrar.php --bases ...`).

- Banco central: catálogo, cadernos (`acervo_arquivos.questoes_base` diz onde estão as questões de cada um), resumo de
  incidência por concurso (`acervo_incidencia`, ligada a `acervo_eventos.id`) com a view materializada
  `mv_incidencia_ano` (lida pelo gráfico e pelos pesos do caderno; atualizada por `diztudo.atualizar_resumos()` ao fim
  de cada rodada de classificação), o resumo das famílias (`familias`, com a questão representante, e
  `familia_concursos`) e a numeração das famílias (`acervo_familia_seq`), única em todas as bases (migração 016).
- Bases (`migrations/bancas/003_cadernos_e_questoes.sql`): `cadernos` (um por arquivo, com o número do concurso),
  `questoes` (classificação enxuta: número, hash, disciplina, assunto, bloco), `questoes_texto` (enunciado, alternativas,
  gabarito, texto de busca e família; uma vez por concurso) e `textos_base`.
- A busca de parecidas de uma questão nova percorre todas as bases da banca; o resumo da família vai para o central, e o
  caderno escolhe as candidatas só pelo central (frequência = concursos distintos), buscando o texto nas bases depois.
  Cada questão é identificada como `<base>:<id>`.
- Cebraspe: concursos com ano até o atual − 10 vão para `cebraspe_antigas`. `php bin/acervo.php rotacionar` move os que
  saíram da janela (copia, confere por contagem e soma de verificação, aponta os cadernos para a nova base no central e
  só então apaga da principal, inclusive os textos-base órfãos); com `questoes.rotacao_mensal = true`, a tarefa da Cebraspe faz isso no dia 1.
  `php bin/acervo.php bases` mede o tamanho de cada base (alerta acima de 850 MB); a tarefa da Cebraspe mede uma vez por dia.
- Testes com Postgres local: `DIZTUDO_TESTE_PG='postgresql://postgres@127.0.0.1:5433' php tests/bases_integracao.php`.

## Disciplinas, assuntos, blocos e estrutura dos editais

- `diztudo.disciplinas` e `diztudo.assuntos` (migração 015) são a taxonomia da classificação; o código lê do banco
  (`RegrasQuestoes::disciplinas()` e `assuntos()`) e usa as constantes como reserva. `apelidos` ajudam a reconhecer o
  nome que o edital dá à disciplina (`RegrasEdital::reconhecer`).
- Bloco de conhecimento (`basicos`, `especificos`, `especializados`, `complementares`): cada questão recebe o bloco do
  último título "CONHECIMENTOS ..." antes dela no caderno ou, sem título, o do arquivo (Cebraspe: `_CB1_`/`_CG1_` = básicos,
  `_001_01` = específicos). Fica em `questoes.bloco` nas bases e em `acervo_incidencia.bloco` no
  central; `GET /acervo/incidencia?bloco=` filtra e a resposta traz `blocos`.
- Estrutura dos editais: `edital_cargos` → `edital_blocos` → `edital_conteudos` (disciplina reconhecida, nome do
  edital, questões, tópicos). A interface extrai com a IA (agora com bloco e nome do bloco) e grava com
  `POST /acervo/editais/{id}/estrutura`; `GET /acervo/editais/{id}?cargo=` devolve a estrutura já gravada para o cargo,
  e a interface a usa sem gastar IA.

## Texto extraído no armazenamento

Cada arquivo tem `tipo` (lista fechada no banco) e `categoria` (`edital`, `prova`, `gabarito` ou `outro`), preenchida pelo
próprio banco a partir do tipo (migração 013; mesma regra em `RegrasAcervo::categoria`). O padrão de resposta das
discursivas conta como gabarito.

O texto extraído de editais, provas, gabaritos e demais documentos fica no armazenamento da banca, compactado (gzip), ao lado do
PDF: chave do PDF + `.txt.gz`, no mesmo depósito (`texto_armazenado = true`; migração 012). O banco central guarda só o
registro (`acervo.editais_no_armazenamento = false` mantém só os editais no banco). Sem PDF
guardado, ou se o armazenamento falhar, o texto fica no banco.

Os textos antigos vão para o armazenamento aos poucos: cada `trabalhar` de banca usa até `acervo.migracao_segundos`, e
`php bin/acervo.php textos [bancas] [segundos]` faz o mesmo na hora. Cada texto é gravado, lido de volta e comparado antes
de ser marcado. As cópias antigas (`texto`, `texto_gz`) continuam no banco como reserva, até a limpeza:
`update diztudo.acervo_arquivos set texto = null, texto_gz = null where texto_armazenado` seguido de
`vacuum full diztudo.acervo_arquivos` (devolve o espaço ao Neon).

## Backup dos PDFs (Dropbox; depois Google Drive)

Os PDFs guardados no armazenamento de cada banca são copiados, aos poucos, para
`/DizTudo/Editais/<Banca>/<ano> - <concurso>/` e `/DizTudo/Provas e Gabaritos/<Banca>/<ano> - <concurso>/Provas/`
(ou `/Gabaritos/`, que inclui os padrões de resposta), conforme a `categoria` do arquivo.
O despachante do `trabalhar` dispara uma tarefa de backup em segundo plano, com trava própria, ao lado da coleta: ela roda
até `backup_dropbox.segundos_processo` (540 s), lê do armazenamento e envia ao Dropbox `backup_dropbox.paralelo` arquivos
ao mesmo tempo (sessões de envio em paralelo e um `finish_batch` por lote, até ~40 MB por lote) e segue de onde a anterior
parou; `php bin/acervo.php backup [segundos]` faz o mesmo na hora. O que já foi copiado fica em
`diztudo.acervo_backups` (migração 011); um arquivo com 3 falhas é deixado de lado, e falta de espaço ou de autorização
interrompe o envio sem marcar os arquivos.

1. Em dropbox.com/developers/apps: *Create app* → *Scoped access* → *Full Dropbox*. Na aba *Permissions*, marcar
   `files.content.write` e salvar. Na aba *Settings*, em *Redirect URIs*, cadastrar
   `https://kovags.com/api/diztudo/backup/dropbox/retorno`.
2. No `config.php` do servidor, o bloco `backup_dropbox` com *App key* e *App secret* (ver `config.example.php`).
3. Logado no DizTudo como dono, abrir `https://kovags.com/api/diztudo/backup/dropbox/autorizar` e permitir. O refresh
   token fica em `config/dropbox_token.json` (fora do Git, permissão 600).
4. Acompanhar em `GET /backup/dropbox` (por banca: guardados, copiados, falhas, pendentes e GB).

## Rodar local

```bash
cd backend
php tests/rodar.php                                       # regras
DIZTUDO_TESTE_DONO='postgresql://dono:senha@127.0.0.1:5432/teste?sslmode=disable' php tests/integracao.php
cp config/config.example.php config/config.php            # ambiente 'dev', origens ['http://127.0.0.1:8765']
php -S 127.0.0.1:8099 public/index.php                    # API
cd .. && python3 -m http.server 8765 --bind 127.0.0.1     # http://127.0.0.1:8765/?api=http://127.0.0.1:8099/api/diztudo
```

O teste de integração apaga e recria os schemas `diztudo` e `neon_auth` do banco indicado: use só um Postgres local.

## Publicar no kovags.com

1. **Banco** (Neon, projeto `diztudo`). As migrações 001 e 002 já foram aplicadas em 05/12/2026.
   * Roles → New role → `diztudo_api` (guarde a senha).
   * Rode `migrations/003_papel_api.sql` com o dono do banco (ou cole no SQL Editor do Neon).
2. **Google**: dá para usar o mesmo cliente OAuth do SplitApp. No Google Cloud Console, em Credenciais, abra o cliente
   e acrescente o URI de redirecionamento `https://kovags.com/api/diztudo/auth/google/retorno`.
3. **Hospedagem** (cPanel → Git Version Control): clone `dkovags/DizTudo` e use *Deploy HEAD Commit*. O
   `.cpanel.yml` da raiz do repositório copia `backend/` para `public_html/api/diztudo/`.
   * Crie `public_html/api/diztudo/config/config.php` a partir do exemplo, com a string do papel `diztudo_api`, o
     `client_id`/`client_secret` do Google e `ambiente = producao`. Permissão `600`.
   * A hospedagem do kovags.com não tem `pdo_pgsql`: use `'driver' => 'neon_http'` (HTTPS, porta 443).
   * IA (opcional): `ia.provedor = 'gemini'` com a chave do Google AI Studio em `ia.chave` (nível gratuito; nele o Google
     pode usar os pedidos para melhorar os produtos). Também aceita `'anthropic'` (pago). Sem chave, a interface esconde a IA.
   * Teste: `https://kovags.com/api/diztudo/saude` deve responder `{"ok":true}`.

## Virada

1. Em `https://diztudo.kovags.com` a interface sempre usa a API (no endereço antigo, só com `?api=1`). Na primeira carga, a API traz o estado
   gravado pela versão anterior (função `diztudo.estado_legado`). Enquanto a API não gravar nada, ou se a versão
   anterior for usada depois, a API volta a trazer o estado antigo; depois que a API grava, a cópia dela vale.
2. Confirmado o funcionamento, `API_LIGADA = true` em `js/dados/api.js`: todo acesso passa a usar a API.
3. Para voltar atrás: `API_LIGADA = false` (ou `?api=0`). A tabela `diztudo.estado` não é alterada pela API.

Depois de algumas semanas estável: `'migracao' => ['legado' => false]` no `config.php` e, se quiser, remover a tabela
`diztudo.estado`, a função `diztudo.estado_legado` e o *Data API* do Neon.
