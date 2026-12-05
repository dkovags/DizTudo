<?php
declare(strict_types=1);

namespace DizTudo\Application;

use DizTudo\Domain\RegrasEstado;
use DizTudo\Repository\EstadoRepository;

/** Casos de uso do documento de estudo: carregar (trazendo o da versão anterior na virada) e gravar dados ou provas. */
final class EstadoService
{
    public function __construct(private readonly EstadoRepository $estados, private readonly bool $trazerLegado = true)
    {
    }

    /** @return array{dados:mixed,provas:mixed,versao:int,agora:string} */
    public function carregar(Contexto $c): array
    {
        if ($this->trazerLegado) $this->estados->trazerLegado($c->usuarioId, $c->email);
        $this->estados->criarVazio($c->usuarioId);
        $e = $this->estados->ler($c->usuarioId);
        return ['dados' => $e['dados'], 'provas' => $e['provas'], 'versao' => $e['versao'], 'agora' => date(DATE_ATOM)];
    }

    public function gravarDados(Contexto $c, mixed $dados, int $bytes): int
    {
        RegrasEstado::validarDados($dados, $bytes);
        $this->estados->criarVazio($c->usuarioId);
        return $this->estados->gravar($c->usuarioId, 'dados', $dados);
    }

    public function gravarProvas(Contexto $c, mixed $provas, int $bytes): int
    {
        RegrasEstado::validarProvas($provas, $bytes);
        $this->estados->criarVazio($c->usuarioId);
        return $this->estados->gravar($c->usuarioId, 'provas', $provas);
    }
}
