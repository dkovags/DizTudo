<?php
declare(strict_types=1);

namespace DizTudo\Domain;

/**
 * Em que base de questões fica cada concurso, pelo registro do banco central (diztudo.questoes_bases):
 *  - base "unica" de uma banca: tudo da banca;
 *  - base "principal" com janela de N anos: concursos com ano > ano atual − N (ou sem ano);
 *  - base "auxiliar": os mais antigos que a janela, dentro do intervalo ano_inicio..ano_fim dela (nulo = aberto).
 * Só bases "ativa" recebem questões novas; as demais continuam sendo lidas.
 */
final class RegrasBases
{
    /**
     * @param list<array{id:string, bancas:list<string>, papel:string, janela_anos:?int, ano_inicio:?int, ano_fim:?int, situacao:string}> $registro
     */
    public static function escolher(array $registro, string $banca, ?int $ano, int $anoAtual): ?string
    {
        $daBanca = array_values(array_filter($registro, fn($b) => in_array($banca, $b['bancas'], true)));
        foreach ($daBanca as $b) {
            if ($b['papel'] !== 'principal') continue;
            $janela = (int)($b['janela_anos'] ?? 0);
            if ($ano === null || $janela <= 0 || $ano > $anoAtual - $janela) return $b['situacao'] === 'ativa' ? $b['id'] : null;
        }
        foreach ($daBanca as $b) {
            if ($b['situacao'] !== 'ativa') continue;
            if ($b['papel'] === 'unica') return $b['id'];
            if ($b['papel'] === 'auxiliar' && ($b['ano_inicio'] === null || ($ano !== null && $ano >= $b['ano_inicio']))
                && ($b['ano_fim'] === null || ($ano !== null && $ano <= $b['ano_fim']))) return $b['id'];
        }
        return null;
    }

    /** Último ano que já sai da janela da base principal (os concursos até ele vão para a auxiliar). */
    public static function limiteJanela(int $janela, int $anoAtual): int
    {
        return $anoAtual - $janela;
    }

    /** Linha do banco (bancas como '{a,b}', números como texto) → registro tipado. */
    public static function linha(array $l): array
    {
        $num = fn($v) => $v === null || $v === '' ? null : (int)$v;
        $bancas = is_array($l['bancas']) ? $l['bancas'] : array_values(array_filter(explode(',', trim((string)$l['bancas'], '{}'))));
        return ['id' => (string)$l['id'], 'bancas' => $bancas, 'papel' => (string)$l['papel'], 'janela_anos' => $num($l['janela_anos'] ?? null),
            'ano_inicio' => $num($l['ano_inicio'] ?? null), 'ano_fim' => $num($l['ano_fim'] ?? null), 'situacao' => (string)($l['situacao'] ?? 'ativa')];
    }

    /** Id de questão visto pela interface: "<base>:<id na base>". @return array{0:string,1:string}|null */
    public static function lerId(string $id): ?array
    {
        return preg_match('/^([a-z0-9_]+):(\d+)$/', $id, $m) ? [$m[1], $m[2]] : null;
    }
}
