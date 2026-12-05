<?php
declare(strict_types=1);

namespace DizTudo\Infra\Ia;

/** Modelo de linguagem usado pela IA do DizTudo (Gemini ou Anthropic; um dublê nos testes). */
interface Modelo
{
    /** @return array{texto:string, entrada:int, saida:int} */
    public function enviar(string $prompt): array;
}
