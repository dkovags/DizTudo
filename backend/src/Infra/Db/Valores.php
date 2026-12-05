<?php
declare(strict_types=1);

namespace DizTudo\Infra\Db;

/** Conversões entre os valores do PHP e o texto que os drivers trocam com o Postgres. */
final class Valores
{
    public static function param(mixed $v): ?string
    {
        if ($v === null) return null;
        if (is_bool($v)) return $v ? 't' : 'f';
        if (is_int($v)) return (string)$v;
        if (is_float($v)) return Json::numero($v);
        if (is_array($v) || is_object($v)) return Json::codificar($v);
        return (string)$v;
    }

    public static function int(?string $v): ?int
    {
        return $v === null ? null : (int)$v;
    }

    public static function float(?string $v): ?float
    {
        return $v === null ? null : (float)$v;
    }

    public static function bool(mixed $v): ?bool
    {
        if ($v === null) return null;
        return in_array($v, [true, 't', 'true', '1', 1], true);
    }

    /** jsonb → objetos (stdClass), para que {} e [] continuem distintos. */
    public static function json(?string $v): mixed
    {
        return $v === null ? null : json_decode($v, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
    }

    /** Troca os "?" por $1, $2… (fora de aspas), para o endpoint HTTP do Neon. */
    public static function numerarMarcadores(string $sql): string
    {
        $out = '';
        $n = 0;
        $aspas = false;
        $len = strlen($sql);
        for ($i = 0; $i < $len; $i++) {
            $c = $sql[$i];
            if ($c === "'") $aspas = !$aspas;
            if ($c === '?' && !$aspas) {
                $out .= '$' . (++$n);
                continue;
            }
            $out .= $c;
        }
        return $out;
    }
}
