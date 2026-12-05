<?php
declare(strict_types=1);

namespace DizTudo\Http;

final class HttpException extends \RuntimeException
{
    public function __construct(public readonly int $status, string $mensagem, public readonly ?string $codigo = null)
    {
        parent::__construct($mensagem);
    }

    public static function proibido(string $msg = 'Você não tem permissão para isso.'): self
    {
        return new self(403, $msg, 'proibido');
    }

    public static function naoEncontrado(string $msg = 'Não encontrado.'): self
    {
        return new self(404, $msg, 'nao_encontrado');
    }
}
