<?php
declare(strict_types=1);

namespace DizTudo\Controller;

use DizTudo\Application\Contexto;
use DizTudo\Application\EstadoService;
use DizTudo\Http\Request;
use DizTudo\Http\Response;

final class EstadoController
{
    public function __construct(private readonly EstadoService $estado)
    {
    }

    /** GET /estado → {dados, provas, versao, agora} */
    public function carregar(Request $r, Contexto $c): Response
    {
        return Response::json($this->estado->carregar($c));
    }

    /** PUT /estado/dados (corpo: o documento de dados) */
    public function dados(Request $r, Contexto $c): Response
    {
        return Response::json(['versao' => $this->estado->gravarDados($c, $r->json(), $r->tamanhoCorpo())]);
    }

    /** PUT /estado/provas (corpo: a lista de provas) */
    public function provas(Request $r, Contexto $c): Response
    {
        return Response::json(['versao' => $this->estado->gravarProvas($c, $r->json(), $r->tamanhoCorpo())]);
    }
}
