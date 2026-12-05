<?php
declare(strict_types=1);

namespace DizTudo\Application;

use DizTudo\Domain\RegrasIa;
use DizTudo\Http\HttpException;
use DizTudo\Infra\Anthropic\ErroIa;
use DizTudo\Infra\Anthropic\Modelo;
use DizTudo\Repository\UsoIaRepository;

/**
 * IA pelo servidor: a chave da Anthropic fica só aqui. A interface monta os pedidos (os mesmos do protótipo no Claude)
 * e o servidor confere sessão, tamanho e limite diário antes de chamar a API.
 */
final class IaService
{
    public function __construct(
        private readonly ?Modelo $cliente,
        private readonly UsoIaRepository $uso,
        private readonly int $limiteDiario,
    ) {
    }

    public function disponivel(): bool
    {
        return $this->cliente !== null;
    }

    /** @return array{texto?:string, valor?:mixed, restantes:int} */
    public function responder(Contexto $c, mixed $prompt, bool $json): array
    {
        if (!$this->cliente) throw new HttpException(503, 'A IA ainda não está ligada no servidor.', 'ia_desligada');
        $prompt = RegrasIa::validarPrompt($prompt);
        $usadas = $this->uso->usadasHoje($c->usuarioId);
        if (!RegrasIa::dentroDoLimite($usadas, $this->limiteDiario)) {
            throw new HttpException(429, "Limite diário de {$this->limiteDiario} pedidos à IA atingido. Volta a liberar amanhã.", 'limite_ia');
        }
        try {
            $r = $this->cliente->enviar($prompt);
        } catch (ErroIa $e) {
            throw new HttpException($e->sobrecarga ? 429 : 502, $e->getMessage(), $e->sobrecarga ? 'rate_limited' : 'ia_falhou');
        }
        $this->uso->registrar($c->usuarioId, $r['entrada'], $r['saida']);
        $restantes = max(0, $this->limiteDiario - $usadas - 1);
        if (!$json) return ['texto' => $r['texto'], 'restantes' => $restantes];
        $valor = RegrasIa::extrairJson($r['texto']);
        if ($valor === null) throw new HttpException(502, 'A IA não devolveu um JSON válido. Tente de novo.', 'ia_json');
        return ['valor' => $valor, 'restantes' => $restantes];
    }
}
