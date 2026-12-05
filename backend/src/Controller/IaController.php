<?php
declare(strict_types=1);

namespace DizTudo\Controller;

use DizTudo\Application\Contexto;
use DizTudo\Application\IaService;
use DizTudo\Http\Request;
use DizTudo\Http\Response;

final class IaController
{
    public function __construct(private readonly IaService $ia)
    {
    }

    /** POST /ia {prompt, json?} → {texto} ou {valor}, e quantos pedidos restam hoje */
    public function responder(Request $r, Contexto $c): Response
    {
        $d = $r->documento();
        return Response::json($this->ia->responder($c, $d['prompt'] ?? null, (bool)($d['json'] ?? false)));
    }
}
