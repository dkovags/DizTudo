<?php
declare(strict_types=1);

namespace DizTudo\Infra\Db;

use DizTudo\Application\Config;
use DizTudo\Domain\RegrasBases;

/**
 * Bases de questões por banca (projetos do Neon). O registro vem do banco central (diztudo.questoes_bases); a conexão
 * de cada base, do config.php: 'questoes_bases' => ['cebraspe' => 'postgresql://...', ...], com o mesmo driver do
 * banco central. O registro só é lido, e cada base só é conectada, quando alguém precisa dela.
 * Base sem conexão no config.php fica de fora: não recebe nem devolve questões.
 */
final class BasesQuestoes
{
    /** @var list<array>|null */
    private ?array $registro = null;
    /** @var array<string, Database> */
    private array $conexoes = [];

    /**
     * @param \Closure(): list<array> $lerRegistro
     * @param \Closure(string): ?Database $conectar
     */
    public function __construct(private readonly \Closure $lerRegistro, private readonly \Closure $conectar, private readonly ?int $anoAtual = null)
    {
    }

    public static function doConfig(Config $config, Database $central): self
    {
        return new self(
            fn() => $central->query('select id, bancas, papel, janela_anos, ano_inicio, ano_fim, situacao from diztudo.questoes_bases order by id'),
            function (string $id) use ($config): ?Database {
                $url = (string)$config->get("questoes_bases.$id", '');
                if ($url === '') return null;
                return match ($config->get('db.driver', 'pdo')) {
                    'neon_http' => new NeonHttpDatabase($url),
                    default => new PdoDatabase($url),
                };
            });
    }

    /**
     * Cópia em que as bases "somente_leitura" recebem questões (só neste processo; o registro do central não muda). Usada
     * pela carga das questões separadas, que grava sem IA enquanto a classificação automática segue pausada (PD0021).
     */
    public function liberadaParaCarga(): self
    {
        return new self(
            fn() => array_map(fn(array $b) => ($b['situacao'] ?? '') === 'somente_leitura' ? ['situacao' => 'ativa'] + $b : $b, $this->registro()),
            fn(string $id) => $this->db($id), $this->anoAtual);
    }

    /** @return list<array> */
    public function registro(): array
    {
        if ($this->registro === null) {
            try {
                $this->registro = array_map([RegrasBases::class, 'linha'], ($this->lerRegistro)());
            } catch (\Throwable) {
                $this->registro = [];   // migração 014 ainda não aplicada
            }
        }
        return $this->registro;
    }

    public function db(string $id): ?Database
    {
        if (!array_key_exists($id, $this->conexoes)) $this->conexoes[$id] = ($this->conectar)($id);
        return $this->conexoes[$id];
    }

    /** Base que recebe as questões de um concurso (banca e ano), se estiver configurada. @return array{0:string,1:Database}|null */
    public function paraGravar(string $banca, ?int $ano): ?array
    {
        $id = RegrasBases::escolher($this->registro(), $banca, $ano, $this->anoAtual ?? (int)date('Y'));
        $db = $id !== null ? $this->db($id) : null;
        return $db ? [$id, $db] : null;
    }

    /** Bases configuradas de uma banca, para leitura. @return array<string, Database> */
    public function daBanca(string $banca): array
    {
        $r = [];
        foreach ($this->registro() as $b) {
            if (in_array($banca, $b['bancas'], true) && ($db = $this->db($b['id']))) $r[$b['id']] = $db;
        }
        return $r;
    }

    /** Bancas com ao menos uma base configurada e ativa. @return list<string> */
    public function bancasConfiguradas(): array
    {
        $r = [];
        foreach ($this->registro() as $b) {
            if ($b['situacao'] === 'ativa' && $this->db($b['id'])) foreach ($b['bancas'] as $x) $r[$x] = $x;
        }
        return array_values($r);
    }

    /** Todas as bases configuradas. @return array<string, Database> */
    public function todas(): array
    {
        $r = [];
        foreach ($this->registro() as $b) if ($db = $this->db($b['id'])) $r[$b['id']] = $db;
        return $r;
    }
}
