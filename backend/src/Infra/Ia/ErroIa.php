<?php
declare(strict_types=1);

namespace DizTudo\Infra\Ia;

final class ErroIa extends \RuntimeException
{
    /**
     * @param bool $sobrecarga limite ou sobrecarga do provedor (passageiro: não conta como falha do caderno)
     * @param int|null $esperarSegundos quanto o provedor pediu para esperar antes de repetir, se disse
     * @param bool $diaria a cota estourada é a diária: repetir hoje não adianta
     */
    public function __construct(string $mensagem, public readonly bool $sobrecarga = false,
        public readonly ?int $esperarSegundos = null, public readonly bool $diaria = false)
    {
        parent::__construct($mensagem);
    }
}
