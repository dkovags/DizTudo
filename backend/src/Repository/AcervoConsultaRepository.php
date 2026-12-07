<?php
declare(strict_types=1);

namespace DizTudo\Repository;

use DizTudo\Domain\RegrasConsultaAcervo;
use DizTudo\Infra\Db\Database;

/** Leitura do acervo para a interface (busca de concursos abertos e realizados). Só consultas. */
final class AcervoConsultaRepository
{
    /** Minúsculas e sem acentos, igual a RegrasConsultaAcervo::dobrar (o banco não tem a extensão unaccent). */
    private const DOBRA = "translate(lower(%s), 'áàâãäéèêëíìîïóòôõöúùûüçñ', 'aaaaaeeeeiiiiooooouuuucn')";

    public function __construct(private readonly Database $db, private readonly ?AcervoRepository $acervo = null)
    {
    }

    /**
     * @param array{situacao:string, banca:?string, orgao:string, cargo:string, pagina:int} $f
     * @return array{itens:list<array>, mais:bool}
     */
    public function buscar(array $f): array
    {
        $params = [];
        $filtroEv = '';
        if ($f['banca'] !== null) { $filtroEv .= ' and coalesce(e.organizadora, e.banca) = ?'; $params[] = $f['banca']; }
        foreach (RegrasConsultaAcervo::palavras($f['orgao']) as $p) { $filtroEv .= ' and ' . sprintf(self::DOBRA, 'e.nome') . " like ? escape '!'"; $params[] = $p; }
        $fases = implode(', ', array_map(fn($x) => "'" . str_replace("'", "''", $x) . "'", RegrasConsultaAcervo::FASES_ABERTAS));
        $situacao = $f['situacao'] === 'abertos'
            ? "(fase in ($fases) or (editais > 0 and provas = 0 and coalesce(ano, 0) >= extract(year from now())::int - 1)) and provas = 0"
            : 'provas > 0';
        $filtroCargo = '';
        foreach (RegrasConsultaAcervo::palavras($f['cargo']) as $p) {
            $filtroCargo .= ' and ' . sprintf(self::DOBRA, "nome || ' ' || coalesce(cargos, '')") . " like ? escape '!'";
            $params[] = $p;
        }
        // abertos: o que saiu por último primeiro; realizados: os concursos mais recentes primeiro
        $ordem = $f['situacao'] === 'abertos' ? 'ultima desc nulls last, nome' : 'ano desc nulls last, ultima desc nulls last, nome';
        $limite = RegrasConsultaAcervo::POR_PAGINA;
        $params[] = $limite + 1;
        $params[] = ($f['pagina'] - 1) * $limite;
        $linhas = $this->db->query(
            "with ev as (
               select e.banca, e.codigo, e.nome, e.ano, e.fase, coalesce(e.organizadora, e.banca) as organizadora,
                 count(a.id) filter (where a.tipo = 'prova_objetiva') as provas,
                 count(a.id) filter (where a.tipo like 'gabarito%') as gabaritos,
                 count(a.id) filter (where a.tipo = 'edital_abertura') as editais,
                 max(a.data_arquivo) as ultima,
                 (array_agg(a.id order by a.data_arquivo desc nulls last) filter (where a.tipo = 'edital_abertura' and t.situacao = 'extraido'))[1] as edital_id,
                 (array_agg(a.url order by a.data_arquivo desc nulls last) filter (where a.tipo = 'edital_abertura'))[1] as edital_url,
                 string_agg(distinct a.descricao, ' || ') filter (where a.tipo = 'prova_objetiva') as cargos
               from diztudo.acervo_eventos e
               left join diztudo.acervo_arquivos a on a.banca = e.banca and a.evento = e.codigo
               left join diztudo.fila_texto t on t.arquivo_id = a.id
               where true $filtroEv
               group by e.banca, e.codigo, e.nome, e.ano, e.fase, e.organizadora)
             select * from ev where $situacao $filtroCargo
             order by $ordem
             limit ? offset ?", $params);
        $mais = count($linhas) > $limite;
        $itens = array_map(fn($l) => [
            'banca' => (string)$l['organizadora'], 'origem' => (string)$l['banca'], 'codigo' => (string)$l['codigo'],
            'nome' => (string)$l['nome'], 'ano' => $l['ano'] !== null ? (int)$l['ano'] : null, 'fase' => $l['fase'],
            'provas' => (int)$l['provas'], 'gabaritos' => (int)$l['gabaritos'], 'editais' => (int)$l['editais'],
            'ultima' => $l['ultima'] !== null ? substr((string)$l['ultima'], 0, 10) : null,
            'edital' => $l['edital_id'] !== null ? (string)$l['edital_id'] : null, 'editalUrl' => $l['edital_url'],
            'cargos' => RegrasConsultaAcervo::cargos($l['cargos']),
        ], array_slice($linhas, 0, $limite));
        return ['itens' => $itens, 'mais' => $mais];
    }

    /** Texto de um edital do acervo, para a extração do conteúdo programático. */
    public function textoEdital(string $id): ?array
    {
        $l = $this->db->one('select a.id, a.tipo, a.descricao, a.url, e.nome from diztudo.acervo_arquivos a
            join diztudo.acervo_eventos e on e.banca = a.banca and e.codigo = a.evento where a.id = ?', [$id]);
        if (!$l || !in_array($l['tipo'], RegrasConsultaAcervo::TIPOS_TEXTO, true)) return null;
        $texto = ($this->acervo ?? new AcervoRepository($this->db))->texto($id);
        if ($texto === null) return null;
        return ['id' => (string)$l['id'], 'concurso' => (string)$l['nome'], 'url' => (string)$l['url'],
            'texto' => mb_substr($texto, 0, RegrasConsultaAcervo::MAX_TEXTO), 'cortado' => mb_strlen($texto) > RegrasConsultaAcervo::MAX_TEXTO];
    }
}
