<?php
declare(strict_types=1);

namespace DizTudo\Infra\Backup;

/** Falha num envio. $parar: problema geral (sem espaço, sem autorização), que vale para todos os arquivos. */
final class ErroBackup extends \RuntimeException
{
    public function __construct(string $mensagem, public readonly bool $parar = false)
    {
        parent::__construct($mensagem);
    }
}
