<?php
declare(strict_types=1);

namespace DizTudo\Domain;

/** Limites de uso da IA e leitura de JSON nas respostas do modelo. */
final class RegrasIa
{
    public const MAX_PROMPT = 160_000;   // caracteres (edital longo ou trecho de caderno com a lista de tópicos)

    public static function validarPrompt(mixed $p): string
    {
        if (!is_string($p) || trim($p) === '') throw new ErroValidacao('Pedido à IA vazio.');
        if (mb_strlen($p) > self::MAX_PROMPT) throw new ErroValidacao('Pedido à IA longo demais.');
        return $p;
    }

    public static function dentroDoLimite(int $usadas, int $limiteDiario): bool
    {
        return $usadas < $limiteDiario;
    }

    /**
     * Extrai o JSON da resposta do modelo: aceita o texto puro, um bloco ```json``` ou o primeiro objeto/lista do texto.
     * Devolve null se não houver JSON válido.
     */
    public static function extrairJson(string $texto): mixed
    {
        $t = trim($texto);
        if (preg_match('/```(?:json)?\s*(.*?)```/s', $t, $m)) $t = trim($m[1]);
        $tentar = static function (string $s): mixed {
            try { return json_decode($s, false, 512, JSON_THROW_ON_ERROR); } catch (\JsonException) { return null; }
        };
        $v = $tentar($t);
        if ($v !== null) return $v;
        foreach (['{' => '}', '[' => ']'] as $a => $f) {
            $i = strpos($t, $a);
            $j = strrpos($t, $f);
            if ($i !== false && $j !== false && $j > $i) {
                $v = $tentar(substr($t, $i, $j - $i + 1));
                if ($v !== null) return $v;
            }
        }
        return null;
    }
}
