# API do DizTudo (PHP)

Mesmo padrão da API do SplitApp: PHP 8.1 ou superior, sem *framework* e sem dependências de produção. Extensões:
`curl`, `json`, `mbstring` e, para o driver `pdo`, `pdo_pgsql`. A interface fica no GitHub Pages
(`pessoal.kovags.com/diztudo/`) e fala só com esta API (`kovags.com/api/diztudo`), que é a única a acessar o banco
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

## Rodar local

```bash
cd diztudo/backend
php tests/rodar.php                                       # regras
DIZTUDO_TESTE_DONO='postgresql://dono:senha@127.0.0.1:5432/teste?sslmode=disable' php tests/integracao.php
cp config/config.example.php config/config.php            # ambiente 'dev', origens ['http://127.0.0.1:8765']
php -S 127.0.0.1:8099 public/index.php                    # API
cd ../.. && python3 -m http.server 8765 --bind 127.0.0.1  # http://127.0.0.1:8765/diztudo/?api=http://127.0.0.1:8099/api/diztudo
```

O teste de integração apaga e recria os schemas `diztudo` e `neon_auth` do banco indicado: use só um Postgres local.

## Publicar no kovags.com

1. **Banco** (Neon, projeto `diztudo`). As migrações 001 e 002 já foram aplicadas em 05/12/2026.
   * Roles → New role → `diztudo_api` (guarde a senha).
   * Rode `migrations/003_papel_api.sql` com o dono do banco (ou cole no SQL Editor do Neon).
2. **Google**: dá para usar o mesmo cliente OAuth do SplitApp. No Google Cloud Console, em Credenciais, abra o cliente
   e acrescente o URI de redirecionamento `https://kovags.com/api/diztudo/auth/google/retorno`.
3. **Hospedagem** (cPanel → Git Version Control): clone `dkovags/portal-pessoal` e use *Deploy HEAD Commit*. O
   `.cpanel.yml` da raiz do repositório copia `diztudo/backend` para `public_html/api/diztudo/`.
   * Crie `public_html/api/diztudo/config/config.php` a partir do exemplo, com a string do papel `diztudo_api`, o
     `client_id`/`client_secret` do Google e `ambiente = producao`. Permissão `600`.
   * A hospedagem do kovags.com não tem `pdo_pgsql`: use `'driver' => 'neon_http'` (HTTPS, porta 443).
   * IA (opcional): `ia.provedor = 'gemini'` com a chave do Google AI Studio em `ia.chave` (nível gratuito; nele o Google
     pode usar os pedidos para melhorar os produtos). Também aceita `'anthropic'` (pago). Sem chave, a interface esconde a IA.
   * Teste: `https://kovags.com/api/diztudo/saude` deve responder `{"ok":true}`.

## Virada

1. Abra `https://pessoal.kovags.com/diztudo/?api=1`: a interface usa a API. Na primeira carga, a API traz o estado
   gravado pela versão anterior (função `diztudo.estado_legado`). Enquanto a API não gravar nada, ou se a versão
   anterior for usada depois, a API volta a trazer o estado antigo; depois que a API grava, a cópia dela vale.
2. Confirmado o funcionamento, `API_LIGADA = true` em `js/dados/api.js`: todo acesso passa a usar a API.
3. Para voltar atrás: `API_LIGADA = false` (ou `?api=0`). A tabela `diztudo.estado` não é alterada pela API.

Depois de algumas semanas estável: `'migracao' => ['legado' => false]` no `config.php` e, se quiser, remover a tabela
`diztudo.estado`, a função `diztudo.estado_legado` e o *Data API* do Neon.
