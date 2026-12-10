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
use DizTudo\Domain\RegrasEdital;
use DizTudo\Repository\EditaisRepository;
use DizTudo\Repository\TaxonomiaRepository;

/** Consulta ao acervo de provas pela interface (somente leitura, para usuários autorizados). */
final class AcervoController
{
    public function __construct(private readonly AcervoConsultaRepository $acervo, private readonly ?QuestoesRepository $questoes = null,
        private readonly ?\DizTudo\Application\CadernoService $caderno = null, private readonly ?EditaisRepository $editais = null,
        private readonly ?TaxonomiaRepository $taxonomia = null, private readonly ?\DizTudo\Repository\ResumosRepository $resumos = null)
    {
    }

    /** GET /acervo/concursos?situacao=abertos|realizados&banca=&orgao=&cargo=&pagina= */
    public function concursos(Request $r, Contexto $c): Response
    {
        return Response::json($this->acervo->buscar(RegrasConsultaAcervo::filtros($r->query)));
    }

    /**
     * GET /acervo/editais/{id}?cargo= → texto extraído do edital, para a IA montar o conteúdo programático; com o cargo,
     * também a estrutura já gravada por uma extração anterior ("estrutura", no formato da extração), que dispensa a IA.
     */
    public function edital(Request $r, Contexto $c): Response
    {
        $id = (string)($r->rota['id'] ?? '');
        if (!ctype_digit($id)) throw HttpException::naoEncontrado('Edital não encontrado.');
        $e = $this->acervo->textoEdital($id);
        if (!$e) throw HttpException::naoEncontrado('Edital não encontrado ou ainda sem texto.');
        $cargo = trim((string)($r->query['cargo'] ?? ''));
        $gravada = ($cargo !== '' && $this->editais) ? $this->editais->buscar($id, $cargo) : null;
        return Response::json($e + ['estrutura' => $gravada ? RegrasEdital::paraInterface($gravada['cargo'], $gravada['blocos']) : null]);
    }

    /**
     * POST /acervo/editais/{id}/estrutura {cargo, disciplinas:[{nome, bloco, nomeBloco, questoes, topicos}]} → grava a
     * estrutura extraída pela interface, com a disciplina reconhecida e os blocos de conhecimento, para os próximos.
     */
    public function gravarEstrutura(Request $r, Contexto $c): Response
    {
        $id = (string)($r->rota['id'] ?? '');
        if (!ctype_digit($id) || !$this->editais || !$this->taxonomia) throw HttpException::naoEncontrado('Edital não encontrado.');
        if (!$this->acervo->textoEdital($id)) throw HttpException::naoEncontrado('Edital não encontrado ou ainda sem texto.');
        $dados = json_decode(json_encode($r->documento()), true);
        $e = RegrasEdital::estrutura($dados, $this->taxonomia->paraReconhecer());
        $this->editais->gravar($id, $e);
        return Response::json(['ok' => true, 'estrutura' => RegrasEdital::paraInterface($e['cargo'], $e['blocos'])]);
    }

    /**
     * GET /acervo/incidencia?banca=&anos=1|2|3|5|10&disciplina= → o que a banca mais cobra: questões por disciplina e
     * assunto (questões repetidas no mesmo concurso contam uma vez), com o tamanho da amostra.
     */
    public function incidencia(Request $r, Contexto $c): Response
    {
        $f = RegrasConsultaAcervo::filtrosIncidencia($r->query, (int)date('Y'));
        $d = $this->questoes->incidencia($f['banca'], $f['desde'], $f['disciplina'], $f['bloco']);
        $d['linhas'] = array_map(fn($l) => $l + ['nomeDisciplina' => RegrasQuestoes::disciplinas()[$l['disciplina']] ?? $l['disciplina'],
            'nomeAssunto' => $l['assunto'] !== null ? (RegrasQuestoes::assuntos()[$l['disciplina']][$l['assunto']] ?? null) : null], $d['linhas']);
        return Response::json($d + ['filtros' => $f, 'piloto' => RegrasQuestoes::BANCAS_PILOTO,
            'hierarquia' => RegrasQuestoes::hierarquia()[$f['disciplina'] ?? ''] ?? [],
            'nomesAssuntos' => RegrasQuestoes::assuntos()[$f['disciplina'] ?? ''] ?? [],
            'comAssuntos' => array_keys(RegrasQuestoes::assuntos())]);
    }

    /**
     * GET /acervo/resumo/{orgaos|cargos|editais}?banca=&orgao=&cargo=&disciplina=&busca= → incidência por órgão ou por
     * cargo (sem órgão ou cargo, a lista para escolher) e o que os editais estruturados pedem (por disciplina ou assunto).
     */
    public function resumo(Request $r, Contexto $c): Response
    {
        if ($this->resumos === null) return Response::json(['erro' => 'resumos indisponíveis'], 503);
        $f = RegrasConsultaAcervo::filtrosResumo((string)($r->rota['tipo'] ?? ''), $r->query);
        $d = $this->resumos->consultar($f);
        $disc = RegrasQuestoes::disciplinas();
        $ass = RegrasQuestoes::assuntos();
        if (isset($d['linhas'])) {
            $d['linhas'] = array_map(fn($l) => $l + ['nomeDisciplina' => $disc[$l['disciplina'] ?? ''] ?? ($l['disciplina'] ?? null),
                'nomeAssunto' => isset($l['assunto']) ? ($ass[$l['disciplina'] ?? $f['disciplina'] ?? ''][$l['assunto']] ?? $l['assunto']) : null], $d['linhas']);
        }
        return Response::json($d + ['filtros' => $f]);
    }

    /** Catálogo ativo, autenticado, sem questões, dados pessoais ou alterações de estado. */
    public function taxonomia(Request $r, Contexto $c): Response
    {
        return Response::json(RegrasQuestoes::catalogoNavegacao());
    }

    /** GET /acervo/caderno?banca=&disciplina=&assunto=&anos=&n=&criterio=recorrentes|assuntos → questões reais com gabarito */
    public function caderno(Request $r, Contexto $c): Response
    {
        $f = RegrasConsultaAcervo::filtrosCaderno($r->query, (int)date('Y'));
        return Response::json($this->caderno->montar($f) + ['filtros' => $f, 'disciplinas' => array_intersect_key(RegrasQuestoes::disciplinas(), RegrasQuestoes::assuntos()),
            'hierarquia' => RegrasQuestoes::hierarquia()[$f['disciplina']] ?? [], 'assuntos' => RegrasQuestoes::assuntos()[$f['disciplina']]]);
    }
}
