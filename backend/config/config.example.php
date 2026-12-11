<?php
// Copie para config/config.php (fora do Git, permissão 600) e preencha. Variáveis de ambiente DIZTUDO_* sobrepõem estes valores.
return [
    'app' => [
        'ambiente'     => 'producao',                        // 'dev' libera POST /auth/dev (login sem Google) e cookie sem Secure
        'base_path'    => '/api/diztudo',                    // caminho da API no domínio
        'url_frontend' => 'https://diztudo.kovags.com/',
        'origens'      => ['https://diztudo.kovags.com', 'https://pessoal.kovags.com'],    // CORS e destino permitido depois do login
        'dono_email'   => 'kovags@gmail.com',                // sempre tem acesso; os demais vêm de diztudo.autorizados
    ],
    'db' => [
        // 'pdo' (pdo_pgsql, porta 5432) ou 'neon_http' (HTTPS, porta 443; para hospedagens que bloqueiam a 5432)
        'driver' => 'pdo',         // o kovags.com tem pdo_pgsql desde 10/12/2026 (PD0031 F2)
        // papel diztudo_api (migração 003), não o dono do banco
        'url'    => 'postgresql://diztudo_api:SENHA@ep-little-poetry-b6g84hgd-pooler.c-2.sa-east-1.aws.neon.tech/neondb?sslmode=require',
    ],
    'google' => [
        'client_id'     => 'XXXX.apps.googleusercontent.com',
        'client_secret' => 'GOCSPX-XXXX',
        'redirect_uri'  => 'https://kovags.com/api/diztudo/auth/google/retorno',
    ],
    'ia' => [                                             // sem chave, a IA fica desligada (a interface esconde os recursos)
        'provedor'      => 'gemini',                      // 'gemini' (nível gratuito do Google AI Studio) ou 'anthropic'
        'chave'         => '',                            // chave da API do provedor
        'modelo'        => 'gemini-3.5-flash',            // com 'anthropic': 'claude-sonnet-5-5'
        'max_tokens'    => 8000,
        'limite_diario' => 300,                           // pedidos por usuário por dia (controle de custo e da cota gratuita)
        // opcional: IA só da classificação de questões (o resto continua com o provedor acima)
        // 'classificacao' => ['provedor' => 'anthropic', 'modelo' => 'claude-haiku-5-5', 'chave' => 'sk-ant-...', 'max_tokens' => 8000],
        // 'classificacao_diaria' => 400,                 // pedidos de classificação por dia
    ],
    'armazenamento' => [                                  // PDFs do acervo (Neon Object Storage, S3); sem endpoint, não guarda PDFs
        'endpoint' => 'https://br-icy-leaf-bcqt10z2.storage.c-16.us-east-1.aws.neon.tech',
        'regiao'   => 'us-east-1',
        'bucket'   => 'provas',
        'chave'    => 'nak_live_...',                    // token_id da credencial (storage:read e storage:write)
        'segredo'  => 'nsk_live_...',
    ],
    'armazenamento_fgv' => [                              // PDFs da FGV, num segundo projeto (outros 5 GB gratuitos)
        'endpoint' => 'https://br-divine-fire-bcf11wse.storage.c-16.us-east-1.aws.neon.tech',
        'regiao'   => 'us-east-1',
        'bucket'   => 'provas',
        'chave'    => 'nak_live_...',
        'segredo'  => 'nsk_live_...',
    ],
    'armazenamento_fcc' => [                              // PDFs da FCC (vindos do Estude Grátis), num terceiro projeto
        'endpoint' => 'https://br-shiny-surf-bbtj3epl.storage.c-15.us-east-1.aws.neon.tech',
        'regiao'   => 'us-east-1',
        'bucket'   => 'provas',
        'chave'    => 'nak_live_...',
        'segredo'  => 'nsk_live_...',
    ],
    'armazenamento_quadrix' => [                          // PDFs e ZIPs da Quadrix (site oficial), num quarto projeto
        'endpoint' => 'https://br-plain-union-bb768626.storage.c-15.us-east-1.aws.neon.tech',
        'regiao'   => 'us-east-1',
        'bucket'   => 'provas',
        'chave'    => 'nak_live_...',
        'segredo'  => 'nsk_live_...',
    ],
    'armazenamento_vunesp' => [                  // PDFs da Vunesp (vindos do Estude Grátis), num projeto próprio
        'endpoint' => 'https://br-sparkling-shadow-bcbi84nu.storage.c-16.us-east-1.aws.neon.tech',
        'regiao'   => 'us-east-1',
        'bucket'   => 'provas',
        'chave'    => 'nak_live_...',
        'segredo'  => 'nsk_live_...',
    ],
    'armazenamento_funrio' => [                  // PDFs da Funrio (vindos do Estude Grátis), num projeto próprio
        'endpoint' => 'https://br-withered-salad-bcr9ijm9.storage.c-16.us-east-1.aws.neon.tech',
        'regiao'   => 'us-east-1',
        'bucket'   => 'provas',
        'chave'    => 'nak_live_...',
        'segredo'  => 'nsk_live_...',
    ],
    'armazenamento_consulplan' => [              // PDFs da Consulplan (vindos do Estude Grátis), num projeto próprio
        'endpoint' => 'https://br-solitary-math-bc4s04w5.storage.c-16.us-east-1.aws.neon.tech',
        'regiao'   => 'us-east-1',
        'bucket'   => 'provas',
        'chave'    => 'nak_live_...',
        'segredo'  => 'nsk_live_...',
    ],
    'armazenamento_cesgranrio' => [              // PDFs da Cesgranrio (portal oficial e Estude Grátis), num projeto próprio
        'endpoint' => 'https://br-lingering-pond-bbpwhnw7.storage.c-15.us-east-1.aws.neon.tech',
        'regiao'   => 'us-east-1',
        'bucket'   => 'provas',
        'chave'    => 'nak_live_...',
        'segredo'  => 'nsk_live_...',
    ],
    'armazenamento_ibfc' => [                    // PDFs do IBFC (portal oficial e Estude Grátis), num projeto próprio
        'endpoint' => 'https://br-rough-forest-bc77sdof.storage.c-16.us-east-1.aws.neon.tech',
        'regiao'   => 'us-east-1',
        'bucket'   => 'provas',
        'chave'    => 'nak_live_...',
        'segredo'  => 'nsk_live_...',
    ],
    'questoes_bases' => [                        // questões por banca, cada base num projeto do Neon (papel diztudo_api, pooled)
        'cebraspe'         => 'postgresql://diztudo_api:SENHA@ep-....c-2.sa-east-1.aws.neon.tech/neondb?sslmode=require',
        'cebraspe_antigas' => 'postgresql://diztudo_api:SENHA@ep-....c-2.sa-east-1.aws.neon.tech/neondb?sslmode=require',
        'fcc'              => '...',
        'fgv'              => '...',
        'grupo_a'          => '...',             // Vunesp, Cesgranrio, IBFC, Quadrix, Consulplan
        'grupo_b'          => '...',             // Funrio e as bancas novas
    ],
    'questoes' => ['rotacao_mensal' => false],   // true: no dia 1, a tarefa da Cebraspe passa para a base antiga o que saiu da janela de 10 anos
    'acervo' => [                                // opcional
        'editais_no_armazenamento' => true,          // false: texto dos editais fica no banco (o resto vai para o armazenamento)
        'migracao_segundos'        => 120,           // tempo, a cada 'trabalhar' de banca, para levar textos antigos ao armazenamento
    ],
    'backup_dropbox' => [                        // cópia dos PDFs no Dropbox (sem chave_app, desligado); app em dropbox.com/developers
        'chave_app'   => '',                         // App key (acesso "Full Dropbox", permissão files.content.write)
        'segredo_app' => '',                         // App secret
        'pasta'       => '/DizTudo',                 // Editais/ e Provas e Gabaritos/ ficam dentro dela
        'segundos_processo' => 540,                  // tempo de cada tarefa de backup, disparada em segundo plano (0 pausa o backup)
        'paralelo'    => 6,                          // arquivos lidos e enviados ao mesmo tempo
        'ativo'       => false,                      // desde 08/12/2026 o backup dos PDFs é só no Google Drive; true religa o Dropbox
        // depois, abrir /api/diztudo/backup/dropbox/autorizar logado como dono: o refresh token vai para config/dropbox_token.json
    ],
    'sessao' => [
        'cookie' => 'diztudo_sessao',
        'dias'   => 30,
    ],
];
