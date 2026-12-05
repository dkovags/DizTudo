<?php
declare(strict_types=1);

namespace DizTudo\Domain;

/** Dados que não passam nas regras do DizTudo (vira HTTP 422). */
final class ErroValidacao extends \DomainException
{
}
