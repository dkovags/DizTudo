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
        if (isset($r->query['detalhe'])) {
            $tipo = $r->query['detalhe'];
            $busca = $r->query['busca'] ?? '';
            $pagina = $r->query['pagina'] ?? '1';
            if (!is_string($tipo) || !in_array($tipo, ['disciplinas','conceitos','novos','aliases','confirmados','ocorrencias','orfas','homologados'], true)
                || !is_string($busca) || !is_scalar($pagina) || !ctype_digit((string)$pagina)) {
                throw new HttpException(400, 'Filtro inválido.');
            }
            return Response::json($this->repo->detalhe($tipo, trim(mb_substr($busca, 0, 200)), max(1, min(100000, (int)$pagina))));
        }
        return Response::json($this->repo->painel() + ['gerado_em' => gmdate('c')]);
    }
}
