<?php
declare(strict_types=1);

namespace DizTudo\Infra\Anthropic;

/** Modelo de linguagem usado pela IA do DizTudo (a API da Anthropic em produção; um dublê nos testes). */
interface Modelo
{
    /** @return array{texto:string, entrada:int, saida:int} */
    public function enviar(string $prompt): array;
}
