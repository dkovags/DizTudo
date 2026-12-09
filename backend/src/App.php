<?php
declare(strict_types=1);

namespace DizTudo;

use DizTudo\Application\AutenticacaoService;
use DizTudo\Application\Config;
use DizTudo\Application\EstadoService;
use DizTudo\Application\IaService;
use DizTudo\Controller\AuthController;
use DizTudo\Controller\EstadoController;
use DizTudo\Controller\IaController;
use DizTudo\Domain\ErroValidacao;
use DizTudo\Http\Cookies;
use DizTudo\Http\HttpException;
use DizTudo\Http\Request;
use DizTudo\Http\Response;
use DizTudo\Http\Router;
use DizTudo\Infra\Anthropic\ClienteAnthropic;
use DizTudo\Infra\Ia\Modelo;
use DizTudo\Infra\Db\Database;
use DizTudo\Infra\Db\BasesQuestoes;
use DizTudo\Infra\Db\ErroBanco;
use DizTudo\Infra\Db\NeonHttpDatabase;
use DizTudo\Infra\Db\PdoDatabase;
use DizTudo\Infra\Gemini\ClienteGemini;
use DizTudo\Infra\Google\GoogleOAuth;
use DizTudo\Repository\EstadoRepository;
use DizTudo\Repository\SessaoRepository;
use DizTudo\Repository\UsoIaRepository;
use DizTudo\Repository\UsuarioRepository;
use DizTudo\Repository\AcervoConsultaRepository;
use DizTudo\Repository\AcervoRepository;
use DizTudo\Repository\EditaisRepository;
use DizTudo\Repository\TaxonomiaRepository;
use DizTudo\Domain\RegrasQuestoes;
use DizTudo\Infra\Armazenamento\Depositos;
use DizTudo\Repository\QuestoesRepository;
use DizTudo\Controller\AcervoController;
use DizTudo\Controller\BackupController;
use DizTudo\Repository\BackupRepository;

/**
 * Monta as camadas (infra → repositórios → serviços → controllers), registra as rotas e trata cada
 * requisição: CORS, proteção contra CSRF, sessão e conversão de erros em respostas JSON.
 * Mesmo desenho da API do SplitApp.
 */
final class App
{
    private Router $router;
    private AutenticacaoService $auth;
    private Cookies $cookies;

    public function __construct(private readonly Config $config, ?Database $db = null, ?Modelo $ia = null)
    {
        $db ??= self::conectar($config);

        $google = $config->get('google.client_id')
            ? new GoogleOAuth((string)$config->get('google.client_id'), (string)$config->exigir('google.client_secret'),
                (string)$config->exigir('google.redirect_uri'))
            : null;
        $this->auth = new AutenticacaoService($config, $google, new UsuarioRepository($db), new SessaoRepository($db));
        $this->cookies = new Cookies((string)$config->get('sessao.cookie', 'diztudo_sessao'), (string)$config->get('app.base_path', ''),
            (int)$config->get('sessao.dias', 30), !$config->dev() || (bool)$config->get('sessao.seguro', false));

        $ia ??= self::modelo($config);
        $iaServ = new IaService($ia, new UsoIaRepository($db), (int)$config->get('ia.limite_diario', 300));

        $authC = new AuthController($this->auth, $this->cookies, $iaServ->disponivel());
        $estadoC = new EstadoController(new EstadoService(new EstadoRepository($db), (bool)$config->get('migracao.legado', true)));
        $iaC = new IaController($iaServ);
        // texto no armazenamento: os clientes S3 só são montados se uma leitura precisar deles
        $acervoRepo = new AcervoRepository($db);
        $acervoRepo->usarArmazenamento(fn() => Depositos::montar($config, $acervoRepo)['armazenamentos'],
            (bool)$config->get('acervo.editais_no_armazenamento', true));
        // questões nas bases das bancas (registro no central, conexões no config.php; tudo sob demanda)
        $basesQ = BasesQuestoes::doConfig($config, $db);
        $questoesRepo = new QuestoesRepository($db, $basesQ);
        // disciplinas e assuntos do banco (migração 015), lidos só quando alguém precisar; sem as tabelas, as constantes
        RegrasQuestoes::usarTaxonomia(fn() => (new TaxonomiaRepository($db))->carregar());
        $acervoC = new AcervoController(new AcervoConsultaRepository($db, $acervoRepo), $questoesRepo,
            new \DizTudo\Application\CadernoService(new \DizTudo\Repository\ItensRepository($db, $basesQ), $questoesRepo),
            new EditaisRepository($db), new TaxonomiaRepository($db), new \DizTudo\Repository\ResumosRepository($db));

        $backupC = new BackupController($config, dirname(__DIR__) . '/config', new BackupRepository($db));

        $r = $this->router = new Router();
        $r->add('GET', '/saude', fn() => Response::json(['ok' => true]), true);
        $r->add('GET', '/versao', fn() => Response::json(['versao' => trim((string)@file_get_contents(dirname(__DIR__) . '/versao.txt')) ?: 'desconhecida']), true);
        // diagnóstico temporário (09/12/2026): o PHP da hospedagem fala com PostgreSQL local? Sem dados nem segredos; sai depois.
        $r->add('GET', '/diagnostico/postgres', fn() => Response::json(self::diagnosticoPostgres()), true);
        $r->add('GET', '/auth/google', [$authC, 'google'], true);
        $r->add('GET', '/auth/google/retorno', [$authC, 'retorno'], true);
        $r->add('POST', '/auth/dev', [$authC, 'dev'], true);
        $r->add('POST', '/auth/sair', [$authC, 'sair'], true);
        $r->add('GET', '/eu', [$authC, 'eu']);
        $r->add('GET', '/auth/registro', [$authC, 'registro']);
        $r->add('GET', '/estado', [$estadoC, 'carregar']);
        $r->add('PUT', '/estado/dados', [$estadoC, 'dados']);
        $r->add('PUT', '/estado/provas', [$estadoC, 'provas']);
        $r->add('POST', '/ia', [$iaC, 'responder']);
        $r->add('GET', '/acervo/concursos', [$acervoC, 'concursos']);
        $r->add('GET', '/acervo/editais/{id}', [$acervoC, 'edital']);
        $r->add('POST', '/acervo/editais/{id}/estrutura', [$acervoC, 'gravarEstrutura']);
        $r->add('GET', '/acervo/incidencia', [$acervoC, 'incidencia']);
        $r->add('GET', '/acervo/caderno', [$acervoC, 'caderno']);
        $r->add('GET', '/acervo/resumo/{tipo}', [$acervoC, 'resumo']);
        $r->add('GET', '/taxonomia/painel', [new \DizTudo\Controller\TaxonomiaController(new \DizTudo\Repository\TaxonomiaPrepRepository($db)), 'painel']);
        $r->add('GET', '/backup/dropbox', [$backupC, 'situacao']);
        $r->add('GET', '/backup/dropbox/autorizar', [$backupC, 'autorizar']);
        $r->add('GET', '/backup/dropbox/retorno', [$backupC, 'retorno']);
        $gdriveC = new \DizTudo\Controller\BackupGdriveController($config, dirname(__DIR__) . '/config', new BackupRepository($db));
        $r->add('GET', '/backup/gdrive', [$gdriveC, 'situacao']);
        $r->add('GET', '/backup/gdrive/autorizar', [$gdriveC, 'autorizar']);
        $r->add('GET', '/backup/gdrive/retorno', [$gdriveC, 'retorno']);
        $r->add('GET', '/backup/gdrive/chaves', [$gdriveC, 'chaves']);
    }

    /** Extensões do PHP e conexão local com o PostgreSQL da hospedagem (diagnóstico temporário, só booleanos e versões). */
    public static function diagnosticoPostgres(): array
    {
        $r = ['php' => PHP_VERSION, 'sapi' => PHP_SAPI, 'pdo_pgsql' => extension_loaded('pdo_pgsql'), 'pgsql' => extension_loaded('pgsql'),
            'drivers_pdo' => class_exists('PDO') ? \PDO::getAvailableDrivers() : []];
        $mods = [];
        foreach (['/opt/alt/php*/usr/lib64/php/modules/pdo_pgsql.so', '/opt/cpanel/ea-php*/root/usr/lib64/php/modules/pdo_pgsql.so'] as $g) {
            foreach (@glob($g) ?: [] as $f) if (preg_match('#/(?:alt/php|ea-php)(\d+)/#', $f, $m)) $mods[] = $m[1];
        }
        $r['versoes_com_pdo_pgsql'] = array_values(array_unique($mods));
        foreach (['localhost' => '127.0.0.1', 'socket' => 'unix:///var/run/postgresql/.s.PGSQL.5432', 'socket_tmp' => 'unix:///tmp/.s.PGSQL.5432'] as $k => $alvo) {
            $e = 0; $m = '';
            $f = @fsockopen($alvo, str_starts_with($alvo, 'unix') ? -1 : 5432, $e, $m, 3);
            $r['porta_' . $k] = $f ? true : false;
            if ($f) fclose($f);
        }
        $r['funcoes_desligadas'] = array_values(array_intersect(['exec', 'shell_exec', 'proc_open', 'popen'], array_map('trim', explode(',', (string)ini_get('disable_functions')))));
        return $r;
    }

    /** Modelo de IA conforme ia.provedor ('gemini', padrão, ou 'anthropic'); sem chave, IA desligada. */
    public static function modelo(Config $config, ?int $maxTokens = null): ?Modelo
    {
        $chave = (string)$config->get('ia.chave', '');
        if ($chave === '') return null;
        $max = $maxTokens ?? (int)$config->get('ia.max_tokens', 8000);
        return match ($config->get('ia.provedor', 'gemini')) {
            'gemini' => new ClienteGemini($chave, (string)$config->get('ia.modelo', 'gemini-3.5-flash'), $max),
            'anthropic' => new ClienteAnthropic($chave, (string)$config->get('ia.modelo', 'claude-sonnet-5-5'), $max),
            default => throw new \RuntimeException('ia.provedor deve ser "gemini" ou "anthropic"'),
        };
    }

    /**
     * Modelo da classificação de questões: o bloco ia.classificacao do config (provedor, modelo, chave, max_tokens), quando
     * houver, para usar por exemplo o Claude Haiku pela API só na classificação e manter o Gemini grátis no resto. Sem o
     * bloco, o mesmo modelo de ia. Devolve o modelo e o rótulo provedor:modelo gravado em cadernos.modelo_ia.
     * @return array{0:?Modelo, 1:string}
     */
    public static function modeloClassificacao(Config $config): array
    {
        $c = $config->get('ia.classificacao');
        if (!is_array($c) || empty($c['chave'])) {
            $prov = (string)$config->get('ia.provedor', 'gemini');
            return [self::modelo($config), $prov . ':' . (string)$config->get('ia.modelo', $prov === 'anthropic' ? 'claude-sonnet-5-5' : 'gemini-3.5-flash')];
        }
        $prov = (string)($c['provedor'] ?? 'anthropic');
        $modelo = (string)($c['modelo'] ?? ($prov === 'anthropic' ? 'claude-haiku-5-5' : 'gemini-3.5-flash'));
        $max = (int)($c['max_tokens'] ?? 8000);
        $m = match ($prov) {
            'gemini' => new ClienteGemini((string)$c['chave'], $modelo, $max),
            'anthropic' => new ClienteAnthropic((string)$c['chave'], $modelo, $max),
            default => throw new \RuntimeException('ia.classificacao.provedor deve ser "gemini" ou "anthropic"'),
        };
        return [$m, "$prov:$modelo"];
    }

    public static function conectar(Config $config): Database
    {
        $url = (string)$config->exigir('db.url');
        return match ($config->get('db.driver', 'pdo')) {
            'neon_http' => new NeonHttpDatabase($url),
            'pdo' => new PdoDatabase($url),
            default => throw new \RuntimeException('db.driver deve ser "pdo" ou "neon_http"'),
        };
    }

    public function tratar(Request $req): Response
    {
        $origem = $req->cabecalho('origin');
        $permitida = $origem !== null && in_array($origem, (array)$this->config->get('app.origens', []), true);
        try {
            if ($req->metodo === 'OPTIONS') {
                if (!$permitida) throw HttpException::proibido('Origem não permitida.');
                $resp = Response::vazio();
                $resp->cabecalhos['Access-Control-Allow-Methods'] = 'GET, POST, PUT, DELETE';
                $resp->cabecalhos['Access-Control-Allow-Headers'] = 'Content-Type, X-DizTudo';
                $resp->cabecalhos['Access-Control-Max-Age'] = '600';
            } else {
                $resp = $this->despachar($req, $origem, $permitida);
            }
        } catch (HttpException $e) {
            $resp = Response::json(['erro' => $e->getMessage(), 'codigo' => $e->codigo], $e->status);
        } catch (ErroValidacao $e) {
            $resp = Response::json(['erro' => $e->getMessage(), 'codigo' => 'validacao'], 422);
        } catch (ErroBanco $e) {
            error_log('[diztudo] banco: ' . $e->getMessage());
            $resp = $e->violouRestricao()
                ? Response::json(['erro' => 'Os dados não passaram nas regras do banco (' . ($e->restricao ?? $e->sqlstate) . ').', 'codigo' => 'restricao'], 422)
                : Response::json(['erro' => 'Erro no banco de dados.', 'codigo' => 'banco'], 500);
        } catch (\Throwable $e) {
            error_log('[diztudo] ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            $resp = Response::json(['erro' => 'Erro interno.', 'codigo' => 'interno'] + ($this->config->dev() ? ['detalhe' => $e->getMessage()] : []), 500);
        }
        if ($permitida) {
            $resp->cabecalhos['Access-Control-Allow-Origin'] = $origem;
            $resp->cabecalhos['Access-Control-Allow-Credentials'] = 'true';
        }
        $resp->cabecalhos['Vary'] = 'Origin';
        $resp->cabecalhos['X-Content-Type-Options'] = 'nosniff';
        $resp->cabecalhos['Cache-Control'] ??= 'no-store';
        return $resp;
    }

    private function despachar(Request $req, ?string $origem, bool $permitida): Response
    {
        [$acao, $publica, $params] = $this->router->resolver($req);
        $req->rota = $params;
        // CSRF: escrita só da origem do app e com o cabeçalho próprio (que força o preflight do CORS)
        if (!in_array($req->metodo, ['GET', 'HEAD'], true)) {
            if ($origem !== null && !$permitida) throw HttpException::proibido('Origem não permitida.');
            if ($req->cabecalho('x-diztudo') !== '1') throw HttpException::proibido('Cabeçalho X-DizTudo ausente.');
        }
        if ($publica) return $acao($req);
        $token = $this->cookies->ler($req);
        $ctx = $this->auth->contexto($token);
        if (!$ctx) throw new HttpException(401, 'Entre com a sua conta Google.', 'sem_sessao');
        $resp = $acao($req, $ctx);
        if ($this->auth->renovarSessao($token)) $resp->cookies[] = $this->cookies->sessao($token);
        return $resp;
    }
}
