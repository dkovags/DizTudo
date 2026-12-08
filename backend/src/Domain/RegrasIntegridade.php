<?php
declare(strict_types=1);
namespace DizTudo\Domain;

/**
 * Integridade da separação de um caderno, sem IA. Desde 08/12/2026 o defeito é tratado por questão (quarentena): as
 * questões defeituosas ficam de fora e as boas seguem para as bases. O caderno inteiro só vai para revisão nos casos
 * graves, em que a separação toda é suspeita:
 *  - número de questão repetido;
 *  - mais de 2 buracos na numeração;
 *  - mais de 25% das questões defeituosas com a numeração completa, ou mais de 10% com buracos (mínimo 1), ou menos
 *    de 10 questões boas;
 *  - gabarito com muitos números que o caderno não tem (mais de 2 e de 10%): o gabarito pareado pode ser de outro caderno.
 * Questão defeituosa: alternativas faltando, vazias ou só com a letra, certo/errado com alternativas, múltipla do tipo minoritário
 * (4 alternativas num caderno de 5, ou o contrário) e a questão logo antes de um buraco (costuma ter engolido a seguinte).
 */
final class RegrasIntegridade
{
    public const MIN_BOAS = 10;

    /**
     * Números das questões defeituosas do caderno, em ordem.
     * @param list<array{n:int, tipo?:string, alternativas?:list<string>}> $questoes
     * @return list<int>
     */
    public static function defeituosas(array $questoes): array
    {
        return array_keys(self::motivosDefeito($questoes));
    }

    /**
     * Motivo de cada questão defeituosa (as de defeituosas()), para o expurgo: alternativas_em_certo_errado,
     * tipo_desconhecido, alternativas_faltando (contagem errada), alternativa_perdida (vazia ou só a letra),
     * tipo_minoritario, antes_de_buraco (a questão antes de um número que falta).
     * @return array<int, string> número => motivo, em ordem de número
     */
    public static function motivosDefeito(array $questoes): array
    {
        $r = [];
        $tipos = array_count_values(array_map(fn($q) => (string)($q['tipo'] ?? ''), $questoes));
        $m4 = $tipos['multipla_4'] ?? 0;
        $m5 = $tipos['multipla_5'] ?? 0;
        $minoria = $m4 > 0 && $m5 > 0 ? ($m4 <= $m5 ? 'multipla_4' : 'multipla_5') : null;
        foreach ($questoes as $q) {
            $tipo = (string)($q['tipo'] ?? '');
            $alts = $q['alternativas'] ?? [];
            if ($tipo === 'certo_errado') {
                if ($alts !== []) $r[(int)$q['n']] = 'alternativas_em_certo_errado';
                continue;
            }
            $esperadas = match ($tipo) { 'multipla_4' => 4, 'multipla_5' => 5, default => 0 };
            // alternativa vazia ou só com a letra de outra ("(B)"): a fórmula ou a figura se perdeu na extração do PDF
            $perdida = fn($a) => trim((string)$a) === '' || preg_match('/^\(?[A-Ea-e]\)$/', trim((string)$a));
            $motivo = match (true) {
                $esperadas === 0 => 'tipo_desconhecido',
                count($alts) !== $esperadas => 'alternativas_faltando',
                (bool)array_filter($alts, $perdida) => 'alternativa_perdida',
                $tipo === $minoria => 'tipo_minoritario',
                default => null,
            };
            if ($motivo !== null) $r[(int)$q['n']] = $motivo;
        }
        $unicos = array_values(array_unique(array_map(fn($q) => (int)$q['n'], $questoes)));
        sort($unicos);
        for ($i = 0; $i + 1 < count($unicos); $i++) {
            if ($unicos[$i + 1] - $unicos[$i] > 1) $r[$unicos[$i]] ??= 'antes_de_buraco';
        }
        ksort($r);
        return $r;
    }

    /**
     * @param list<array{n:int, tipo?:string, alternativas?:list<string>}> $questoes
     * @param array<int, mixed>|null $gabarito número => resposta (null: sem gabarito pareado ainda)
     * @return array{problemas:list<string>, bloqueia:bool, seguradas:list<int>}
     */
    public static function conferir(array $questoes, ?array $gabarito = null): array
    {
        $p = [];
        $nums = array_map(fn($q) => (int)$q['n'], $questoes);
        $unicos = array_values(array_unique($nums));
        $n = count($unicos);
        $duplicados = count($nums) - $n;
        if ($duplicados > 0) $p[] = 'numeracao_duplicada:' . $duplicados;
        $buracos = $unicos ? max($unicos) - min($unicos) + 1 - $n : 0;
        if ($buracos > 0) $p[] = 'numeracao_com_buracos:' . $buracos;
        $incompletas = 0;
        foreach ($questoes as $q) {
            $tipo = $q['tipo'] ?? '';
            $alts = $q['alternativas'] ?? [];
            if ($tipo === 'certo_errado') {
                if ($alts !== []) $incompletas++;
                continue;
            }
            $esperadas = match ($tipo) { 'multipla_4' => 4, 'multipla_5' => 5, default => 0 };
            if ($esperadas === 0 || count($alts) !== $esperadas || array_filter($alts, fn($a) => trim((string)$a) === '')) $incompletas++;
        }
        if ($incompletas > 0) $p[] = 'alternativas_incompletas:' . $incompletas;
        $faltam = 0;
        if ($gabarito) {
            $faltam = count(array_diff(array_keys($gabarito), $unicos));
            $sobram = count(array_diff($unicos, array_keys($gabarito)));
            if ($faltam > 0) $p[] = 'questoes_ausentes_no_caderno:' . $faltam;
            if ($sobram > 0) $p[] = 'questoes_sem_resposta_no_gabarito:' . $sobram;
        }
        $seguradas = self::defeituosas($questoes);
        if ($seguradas) $p[] = 'questoes_seguradas:' . count($seguradas);
        // com a numeração completa, as defeituosas são questões isoladas (fórmulas perdidas na extração): aceita até 25%;
        // com buracos, a separação em si é suspeita: até 10%
        $limite = $buracos === 0 ? intdiv($n, 4) : intdiv($n, 10);
        $bloqueia = $duplicados > 0 || $buracos > 2
            || count($seguradas) > max(1, $limite) || $n - count($seguradas) < self::MIN_BOAS
            || $faltam > max(2, intdiv($n, 10));
        if ($gabarito === []) $p[] = 'sem_gabarito';
        return ['problemas' => $p, 'bloqueia' => $bloqueia, 'seguradas' => $seguradas];
    }
}
