<?php
declare(strict_types=1);

namespace DizTudo\Infra\Db;

/** Divide um arquivo de migração em comandos: ignora comentários "--", respeita aspas simples e blocos $$ ... $$ (funções). */
final class Migracao
{
    /** @return list<string> */
    public static function comandos(string $sql): array
    {
        $cmds = [];
        $atual = '';
        $n = strlen($sql);
        $aspas = false;
        $dolar = null;   // marcador do bloco ($$ ou $nome$) aberto
        for ($i = 0; $i < $n; $i++) {
            $ch = $sql[$i];
            if ($dolar !== null) {
                if (substr($sql, $i, strlen($dolar)) === $dolar) { $atual .= $dolar; $i += strlen($dolar) - 1; $dolar = null; continue; }
                $atual .= $ch;
                continue;
            }
            if ($aspas) {
                $atual .= $ch;
                if ($ch === "'") $aspas = false;
                continue;
            }
            if ($ch === '-' && ($sql[$i + 1] ?? '') === '-') {   // comentário até o fim da linha
                $fim = strpos($sql, "\n", $i);
                $i = $fim === false ? $n : $fim;
                $atual .= "\n";
                continue;
            }
            if ($ch === "'") { $aspas = true; $atual .= $ch; continue; }
            if ($ch === '$' && preg_match('/\G\$[A-Za-z_]*\$/', $sql, $m, 0, $i)) { $dolar = $m[0]; $atual .= $dolar; $i += strlen($dolar) - 1; continue; }
            if ($ch === ';') { $cmds[] = trim($atual); $atual = ''; continue; }
            $atual .= $ch;
        }
        $cmds[] = trim($atual);
        return array_values(array_filter($cmds, fn($c) => $c !== '' && !preg_match('/^(begin|commit)$/i', $c)));
    }
}
