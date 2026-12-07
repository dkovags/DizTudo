<?php
declare(strict_types=1);

namespace DizTudo\Controller;

use DizTudo\Application\Contexto;
use DizTudo\Http\HttpException;
use DizTudo\Http\Request;
use DizTudo\Http\Response;
use DizTudo\Repository\TaxonomiaPrepRepository;

/** Painel de homologação da taxonomia (diztudo.kovags.com/taxonomia). Só o dono vê. */
final class TaxonomiaController
{
    public function __construct(private readonly TaxonomiaPrepRepository $repo)
    {
    }

    /** GET /taxonomia/painel */
    public function painel(Request $r, Contexto $c): Response
    {
        if (!$c->admin) throw HttpException::proibido('Só o administrador vê o painel da taxonomia.');
        return Response::json($this->repo->painel() + ['gerado_em' => gmdate('c')]);
    }
}
