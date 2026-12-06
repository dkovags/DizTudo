<?php
declare(strict_types=1);

namespace DizTudo\Controller;

use DizTudo\Application\Contexto;
use DizTudo\Domain\RegrasConsultaAcervo;
use DizTudo\Http\HttpException;
use DizTudo\Http\Request;
use DizTudo\Http\Response;
use DizTudo\Repository\AcervoConsultaRepository;

/** Consulta ao acervo de provas pela interface (somente leitura, para usuários autorizados). */
final class AcervoController
{
    public function __construct(private readonly AcervoConsultaRepository $acervo)
    {
    }

    /** GET /acervo/concursos?situacao=abertos|realizados&banca=&orgao=&cargo=&pagina= */
    public function concursos(Request $r, Contexto $c): Response
    {
        return Response::json($this->acervo->buscar(RegrasConsultaAcervo::filtros($r->query)));
    }

    /** GET /acervo/editais/{id} → texto extraído do edital, para a IA montar o conteúdo programático */
    public function edital(Request $r, Contexto $c): Response
    {
        $id = (string)($r->rota['id'] ?? '');
        if (!ctype_digit($id)) throw HttpException::naoEncontrado('Edital não encontrado.');
        $e = $this->acervo->textoEdital($id);
        if (!$e) throw HttpException::naoEncontrado('Edital não encontrado ou ainda sem texto.');
        return Response::json($e);
    }
}
