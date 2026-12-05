<?php
declare(strict_types=1);

namespace DizTudo\Infra\Ia;

final class ErroIa extends \RuntimeException
{
    public function __construct(string $mensagem, public readonly bool $sobrecarga = false)
    {
        parent::__construct($mensagem);
    }
}
