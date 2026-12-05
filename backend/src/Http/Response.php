<?php
declare(strict_types=1);

namespace DizTudo\Http;

use DizTudo\Infra\Db\Json;

final class Response
{
    /** @var array<string,string> */
    public array $cabecalhos = [];
    /** @var list<string> */
    public array $cookies = [];

    public function __construct(public int $status = 200, public string $corpo = '')
    {
    }

    public static function json(mixed $dados, int $status = 200): self
    {
        $r = new self($status, Json::codificar($dados));
        $r->cabecalhos['Content-Type'] = 'application/json; charset=utf-8';
        return $r;
    }

    public static function vazio(int $status = 204): self
    {
        return new self($status);
    }

    public static function redirecionar(string $url): self
    {
        $r = new self(302);
        $r->cabecalhos['Location'] = $url;
        return $r;
    }

    public static function binario(string $bytes, string $mime): self
    {
        $r = new self(200, $bytes);
        $r->cabecalhos['Content-Type'] = $mime;
        $r->cabecalhos['Cache-Control'] = 'private, max-age=86400';
        return $r;
    }

    public function enviar(): void
    {
        http_response_code($this->status);
        foreach ($this->cabecalhos as $k => $v) header("$k: $v");
        foreach ($this->cookies as $c) header('Set-Cookie: ' . $c, false);
        echo $this->corpo;
    }
}
