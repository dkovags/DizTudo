<?php
declare(strict_types=1);

namespace DizTudo\Http;

use DizTudo\Infra\Db\Json;

final class Request
{
    /** @var array<string,string> parâmetros da rota ({id}) */
    public array $rota = [];

    public function __construct(
        public readonly string $metodo,
        public readonly string $caminho,
        public readonly array $query,
        public readonly array $cabecalhos,
        public readonly array $cookies,
        private readonly string $corpo,
        public readonly ?string $ip = null,
    ) {
    }

    public static function doAmbiente(string $basePath): self
    {
        $uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        if ($basePath !== '' && str_starts_with($uri, $basePath)) $uri = substr($uri, strlen($basePath));
        $cab = [];
        foreach ($_SERVER as $k => $v) {
            if (str_starts_with($k, 'HTTP_')) $cab[strtolower(str_replace('_', '-', substr($k, 5)))] = (string)$v;
        }
        if (isset($_SERVER['CONTENT_TYPE'])) $cab['content-type'] = (string)$_SERVER['CONTENT_TYPE'];
        return new self(
            strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            '/' . trim($uri, '/'),
            $_GET,
            $cab,
            $_COOKIE,
            (string)file_get_contents('php://input'),
            $_SERVER['REMOTE_ADDR'] ?? null,
        );
    }

    public function cabecalho(string $nome): ?string
    {
        return $this->cabecalhos[strtolower($nome)] ?? null;
    }

    /** Corpo JSON; objetos aninhados ficam como stdClass (mantém {} diferente de []). */
    public function json(): mixed
    {
        if ($this->corpo === '') return null;
        try {
            return Json::decodificar($this->corpo);
        } catch (\JsonException) {
            throw new HttpException(400, 'JSON inválido.');
        }
    }

    /** Corpo como documento (array no primeiro nível). */
    public function documento(): array
    {
        $j = $this->json();
        if (!is_object($j)) throw new HttpException(400, 'Esperava um objeto JSON.');
        return get_object_vars($j);
    }

    public function tamanhoCorpo(): int
    {
        return strlen($this->corpo);
    }
}
