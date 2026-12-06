<?php
declare(strict_types=1);

namespace DizTudo\Controller;

use DizTudo\Application\Contexto;
use DizTudo\Domain\RegrasConsultaAcervo;
use DizTudo\Http\HttpException;
use DizTudo\Http\Request;
use DizTudo\Http\Response;
use DizTudo\Repository\AcervoConsultaRepository;
use DizTudo\Repository\QuestoesRepository;
use DizTudo\Domain\RegrasQuestoes;

/** Consulta ao acervo de provas pela interface (somente leitura, para usuários autorizados). */
final class AcervoController
{
    public function __construct(private readonly AcervoConsultaRepository $acervo, private readonly ?QuestoesRepository $questoes = null,
        private readonly ?\DizTudo\Application\CadernoService $caderno = null)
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

    /**
     * GET /acervo/incidencia?banca=&anos=1|2|3|5|10&disciplina= → o que a banca mais cobra: questões por disciplina e
     * assunto (questões repetidas no mesmo concurso contam uma vez), com o tamanho da amostra.
     */
    public function incidencia(Request $r, Contexto $c): Response
    {
        $f = RegrasConsultaAcervo::filtrosIncidencia($r->query, (int)date('Y'));
        $d = $this->questoes->incidencia($f['banca'], $f['desde'], $f['disciplina']);
        $d['linhas'] = array_map(fn($l) => $l + ['nomeDisciplina' => RegrasQuestoes::DISCIPLINAS[$l['disciplina']] ?? $l['disciplina'],
            'nomeAssunto' => $l['assunto'] !== null ? (RegrasQuestoes::ASSUNTOS[$l['disciplina']][$l['assunto']] ?? null) : null], $d['linhas']);
        return Response::json($d + ['filtros' => $f, 'piloto' => RegrasQuestoes::BANCAS_PILOTO,
            'comAssuntos' => array_keys(RegrasQuestoes::ASSUNTOS)]);
    }

    /** GET /acervo/caderno?banca=&disciplina=&assunto=&anos=&n=&criterio=recorrentes|assuntos → questões reais com gabarito */
    public function caderno(Request $r, Contexto $c): Response
    {
        $f = RegrasConsultaAcervo::filtrosCaderno($r->query, (int)date('Y'));
        return Response::json($this->caderno->montar($f) + ['filtros' => $f, 'assuntos' => RegrasQuestoes::ASSUNTOS[$f['disciplina']]]);
    }
}
