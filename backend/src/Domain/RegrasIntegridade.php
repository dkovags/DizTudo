<?php
declare(strict_types=1);
namespace DizTudo\Domain;

/** Validação conservadora: um problema de integridade impede a classificação automática. */
final class RegrasIntegridade
{
    public static function conferir(array $questoes, ?array $gabarito = null): array
    {
        $p = [];
        $nums = array_column($questoes, 'n');
        $unicos = array_values(array_unique($nums));
        $duplicados = count($nums) - count($unicos);
        if ($duplicados > 0) $p[] = 'numeracao_duplicada:' . $duplicados;
        if ($unicos) {
            $buracos = max($unicos) - min($unicos) + 1 - count($unicos);
            if ($buracos > 0) $p[] = 'numeracao_com_buracos:' . $buracos;
        }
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
        if ($gabarito) {
            $faltam = count(array_diff(array_keys($gabarito), $unicos));
            $sobram = count(array_diff($unicos, array_keys($gabarito)));
            if ($faltam > 0) $p[] = 'questoes_ausentes_no_caderno:' . $faltam;
            if ($sobram > 0) $p[] = 'questoes_sem_resposta_no_gabarito:' . $sobram;
        }
        $bloqueia = $p !== [];
        if ($gabarito === []) $p[] = 'sem_gabarito';
        return ['problemas' => $p, 'bloqueia' => $bloqueia];
    }
}
