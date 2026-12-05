<?php
declare(strict_types=1);

namespace DizTudo\Http;

/** Roteador mínimo: "GET /grupos/{id}/saldos" → callable(Request): Response. */
final class Router
{
    /** @var list<array{string,string,callable,bool}> */
    private array $rotas = [];

    /** $publica = true dispensa sessão (login, saúde). */
    public function add(string $metodo, string $padrao, callable $acao, bool $publica = false): void
    {
        $re = '#^' . preg_replace('#\{(\w+)\}#', '(?P<$1>[A-Za-z0-9_.-]{1,80})', $padrao) . '$#';
        $this->rotas[] = [$metodo, $re, $acao, $publica];
    }

    /** @return array{callable, bool, array<string,string>} */
    public function resolver(Request $req): array
    {
        $metodosDoCaminho = [];
        foreach ($this->rotas as [$metodo, $re, $acao, $publica]) {
            if (!preg_match($re, $req->caminho, $m)) continue;
            $metodosDoCaminho[] = $metodo;
            if ($metodo !== $req->metodo) continue;
            return [$acao, $publica, array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY)];
        }
        if ($metodosDoCaminho) throw new HttpException(405, 'Método não permitido.');
        throw HttpException::naoEncontrado('Rota não encontrada.');
    }
}
