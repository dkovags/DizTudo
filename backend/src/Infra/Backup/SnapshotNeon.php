<?php
declare(strict_types=1);

namespace DizTudo\Infra\Backup;

/**
 * Snapshot diário dos bancos no Neon, às 15h (autorizado pelo Diego em 06/12/2026). O plano só guarda um snapshot por
 * projeto e não tem agendamento automático, então o servidor cria pela API (POST /projects/{id}/branches/{id}/snapshot)
 * com validade até 14h59 do dia seguinte: o anterior já venceu quando o próximo é criado, sem precisar apagar nada.
 * Chave da API em config.php: 'neon' => ['api_key' => '...'].
 */
final class SnapshotNeon
{
    /** projeto => branch principal (o central e as seis bases de questões) */
    public const PROJETOS = [
        'lively-cherry-46934510' => 'br-winter-bar-b60xwh5c',      // diztudo-central (desde 09/12/2026; o antigo, steep-truth, foi suspenso por cota)
        'crimson-mud-97915994' => 'br-lively-silence-b629o84k',    // cebraspe
        'small-sun-21191105' => 'br-royal-unit-b6qicfoi',          // cebraspe_antigas
        'crimson-fog-89427472' => 'br-empty-recipe-b6rnv8sx',      // fcc
        'steep-king-99318951' => 'br-tiny-bread-b6cn1wqt',         // fgv
        'weathered-silence-06572564' => 'br-round-river-b61nd06e', // grupo_a
        'bitter-leaf-49520552' => 'br-dawn-thunder-b6epbjqr',      // grupo_b
    ];
    public const HORA = 15;

    /** @param ?\Closure(string,string):array{0:int,1:string} $post URL, chave → [código HTTP, corpo] (testes) */
    public function __construct(private readonly string $chave, private readonly array $projetos = self::PROJETOS, private readonly ?\Closure $post = null)
    {
    }

    /** Hora de tirar o de hoje? (a partir das 15h, uma vez por dia, pela marca no arquivo) */
    public static function devido(string $marca, ?\DateTimeImmutable $agora = null): bool
    {
        $agora ??= new \DateTimeImmutable('now', new \DateTimeZone('America/Sao_Paulo'));
        if ((int)$agora->format('G') < self::HORA) return false;
        return trim((string)@file_get_contents($marca)) !== $agora->format('Y-m-d');
    }

    /** @return array<string, string> projeto => "ok" ou o erro */
    public function tirar(?\DateTimeImmutable $agora = null): array
    {
        $agora ??= new \DateTimeImmutable('now', new \DateTimeZone('America/Sao_Paulo'));
        $vence = $agora->setTime(self::HORA - 1, 59)->modify('+1 day')->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        $r = [];
        foreach ($this->projetos as $projeto => $branch) {
            $url = "https://console.neon.tech/api/v2/projects/$projeto/branches/$branch/snapshot?" . http_build_query(
                ['name' => 'diario-' . $agora->format('Y-m-d'), 'expires_at' => $vence]);
            try {
                [$codigo, $corpo] = ($this->post ?? self::curl(...))($url, $this->chave);
                // 422 SNAPSHOTS_LIMIT_EXCEEDED: o projeto já tem o seu único snapshot (o de hoje, criado numa rodada anterior)
                $r[$projeto] = $codigo >= 200 && $codigo < 300 ? 'ok'
                    : ($codigo === 422 && str_contains($corpo, 'SNAPSHOTS_LIMIT_EXCEEDED') ? 'ok (já existia)' : "HTTP $codigo " . mb_substr(trim($corpo), 0, 160));
            } catch (\Throwable $e) {
                $r[$projeto] = $e->getMessage();
            }
        }
        return $r;
    }

    /** @return array{0:int, 1:string} */
    private static function curl(string $url, string $chave): array
    {
        $c = curl_init($url);
        curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => '', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $chave, 'Accept: application/json']]);
        $corpo = (string)curl_exec($c);
        $codigo = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        $erro = curl_error($c);
        if ($codigo === 0) throw new \RuntimeException("sem resposta do Neon: $erro");
        return [$codigo, $corpo];
    }
}
