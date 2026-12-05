<?php
declare(strict_types=1);

namespace DizTudo\Infra\Db;

/** JSON no mesmo formato do JSON.stringify do navegador (sem escapar Unicode nem barras; números como no JS). */
final class Json
{
    public const FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS
        | JSON_THROW_ON_ERROR;

    public static function codificar(mixed $v): string
    {
        return json_encode($v, self::FLAGS);
    }

    public static function decodificar(string $s): mixed
    {
        return json_decode($s, false, 512, JSON_THROW_ON_ERROR);
    }

    /** Número como o JS escreve (Number.prototype.toString): 3, 0.1, 1e-7, 1.5e+21. */
    public static function numero(int|float $n): string
    {
        if (is_int($n)) return (string)$n;
        if (is_nan($n) || is_infinite($n)) return 'null';
        if ($n == 0.0) return '0';
        $sinal = $n < 0 ? '-' : '';
        $a = abs($n);
        // dígitos mais curtos que voltam ao mesmo double (serialize_precision = -1)
        $antes = ini_set('serialize_precision', '-1');
        $r = json_encode($a);
        ini_set('serialize_precision', (string)$antes);
        if (!preg_match('/^(\d+)(?:\.(\d+))?(?:[eE]([+-]?\d+))?$/', $r, $m)) return $sinal . $r;
        $digitos = ltrim($m[1] . ($m[2] ?? ''), '0');
        $exp = (int)($m[3] ?? 0) + strlen($m[1]);           // posição do ponto decimal em relação aos dígitos
        if ($digitos === '') return '0';
        $zerosEsq = strlen($m[1] . ($m[2] ?? '')) - strlen(ltrim($m[1] . ($m[2] ?? ''), '0'));
        $exp -= $zerosEsq;
        $digitos = rtrim($digitos, '0');
        $k = strlen($digitos);
        // regra do ECMAScript: n = posição do ponto (1-based), k = número de dígitos
        if ($k <= $exp && $exp <= 21) return $sinal . $digitos . str_repeat('0', $exp - $k);
        if (0 < $exp && $exp <= 21) return $sinal . substr($digitos, 0, $exp) . '.' . substr($digitos, $exp);
        if (-6 < $exp && $exp <= 0) return $sinal . '0.' . str_repeat('0', -$exp) . $digitos;
        $e = $exp - 1;
        $mant = $k === 1 ? $digitos : $digitos[0] . '.' . substr($digitos, 1);
        return $sinal . $mant . 'e' . ($e >= 0 ? '+' : '-') . abs($e);
    }
}
