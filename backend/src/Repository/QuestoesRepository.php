<?php
declare(strict_types=1);

namespace DizTudo\Repository;

use DizTudo\Domain\RegrasQuestoes;
use DizTudo\Infra\Db\BasesQuestoes;
use DizTudo\Infra\Db\Database;

/**
 * Questões separadas dos cadernos e classificadas por disciplina e assunto. A classificação fica na base da banca
 * (acervo_questoes); o banco central guarda o caderno (acervo_arquivos), o resumo de incidência (acervo_incidencia),
 * que o gráfico e os pesos do caderno leem sem acordar as bases, e o uso diário da IA.
 */
final class QuestoesRepository
{
    public function __construct(private readonly Database $db, private readonly ?BasesQuestoes $bases = null)
    {
    }

    /** Cadernos a separar e classificar: provas objetivas com texto, das bancas do piloto com base configurada. */
    public function cadernos(int $n): array
    {
        $bancas = array_values(array_intersect(RegrasQuestoes::BANCAS_PILOTO, $this->bases?->bancasConfiguradas() ?? []));
        if (!$bancas) return [];
        $lista = implode(', ', array_map(fn($b) => "'$b'", $bancas));
        return $this->db->query(
            "select a.id, a.banca, a.evento, a.descricao, a.nome_arquivo, e.ano from diztudo.acervo_arquivos a
               join diztudo.acervo_eventos e on e.banca = a.banca and e.codigo = a.evento
             where a.banca in ($lista) and a.tipo = 'prova_objetiva' and a.status = 'extraido'
               and a.questoes_status is null and a.questoes_tentativas < 3
             order by e.ano desc nulls last, a.id desc limit ?", [$n]);
    }

    /** Classificações já feitas no mesmo concurso (questão repetida em cadernos de cargos diferentes). @return array<string, array> hash => classificação */
    public function conhecidas(Database $base, string $banca, string $evento): array
    {
        $r = [];
        foreach ($base->query('select hash, disciplina, assunto from diztudo.acervo_questoes where banca = ? and evento = ? and disciplina is not null',
            [$banca, $evento]) as $l) $r[$l['hash']] = ['disciplina' => $l['disciplina'], 'assunto' => $l['assunto']];
        return $r;
    }

    /**
     * Grava as questões de um caderno na base, atualiza o resumo de incidência do concurso e marca o caderno como
     * classificado no banco central. Se o central falhar depois da base, o caderno volta para a fila e a regravação
     * na base substitui a anterior.
     */
    public function gravar(array $caderno, array $questoes, string $baseId, Database $base): void
    {
        $base->transaction(function () use ($base, $caderno, $questoes) {
            $base->execute('delete from diztudo.acervo_questoes where arquivo_id = ?', [$caderno['id']]);
            foreach (array_chunk($questoes, 50) as $lote) {
                $valores = [];
                $params = [];
                foreach ($lote as $q) {
                    $valores[] = '(?, ?, ?, ?, ?, ?, ?, ?, ?)';
                    array_push($params, $caderno['id'], $q['n'], $caderno['banca'], $caderno['evento'], $caderno['ano'], $q['hash'], $q['disciplina'], $q['assunto'], $q['bloco'] ?? null);
                }
                $base->execute('insert into diztudo.acervo_questoes (arquivo_id, numero, banca, evento, ano, hash, disciplina, assunto, bloco) values ' . implode(', ', $valores), $params);
            }
        });
        $resumo = $this->resumoDoConcurso($base, (string)$caderno['banca'], (string)$caderno['evento']);
        $db = $this->db;
        $db->transaction(function () use ($db, $caderno, $questoes, $baseId, $resumo) {
            $this->gravarResumo($db, (string)$caderno['banca'], (string)$caderno['evento'], $caderno['ano'] ?? null, $resumo);
            $db->execute("update diztudo.acervo_arquivos set questoes_status = 'classificado', questoes = ?, questoes_base = ? where id = ?",
                [count($questoes), $baseId, $caderno['id']]);
        });
    }

    /** Questões distintas do concurso por disciplina, assunto e bloco, lidas da base. @return list<array{disciplina:string, assunto:string, bloco:string, n:int}> */
    public function resumoDoConcurso(Database $base, string $banca, string $evento): array
    {
        return array_map(fn($l) => ['disciplina' => (string)$l['disciplina'], 'assunto' => (string)$l['assunto'], 'bloco' => (string)$l['bloco'], 'n' => (int)$l['n']], $base->query(
            "select disciplina, coalesce(assunto, '') as assunto, coalesce(bloco, '') as bloco, count(distinct hash) as n from diztudo.acervo_questoes
              where banca = ? and evento = ? and disciplina is not null group by disciplina, coalesce(assunto, ''), coalesce(bloco, '')", [$banca, $evento]));
    }

    /** Substitui o resumo de incidência de um concurso no banco central. */
    public function gravarResumo(Database $db, string $banca, string $evento, mixed $ano, array $resumo): void
    {
        $db->execute('delete from diztudo.acervo_incidencia where banca = ? and evento = ?', [$banca, $evento]);
        foreach (array_chunk($resumo, 100) as $lote) {
            $valores = [];
            $params = [];
            foreach ($lote as $l) { $valores[] = '(?, ?, ?, ?, ?, ?, ?)'; array_push($params, $banca, $evento, $ano, $l['disciplina'], $l['assunto'], $l['bloco'] ?? '', $l['n']); }
            $db->execute('insert into diztudo.acervo_incidencia (banca, evento, ano, disciplina, assunto, bloco, questoes) values ' . implode(', ', $valores), $params);
        }
    }

    public function marcar(string $id, string $status): void
    {
        $this->db->execute('update diztudo.acervo_arquivos set questoes_status = ? where id = ?', [$status, $id]);
    }

    public function falhou(string $id): void
    {
        $this->db->execute("update diztudo.acervo_arquivos set questoes_tentativas = questoes_tentativas + 1,
            questoes_status = case when questoes_tentativas + 1 >= 3 then 'falhou' else null end where id = ?", [$id]);
    }

    public function pedidosHoje(): int
    {
        return (int)($this->db->one('select pedidos from diztudo.acervo_uso_ia where dia = current_date')['pedidos'] ?? 0);
    }

    public function contarPedido(): void
    {
        $this->db->execute('insert into diztudo.acervo_uso_ia (dia, pedidos) values (current_date, 1)
            on conflict (dia) do update set pedidos = diztudo.acervo_uso_ia.pedidos + 1');
    }

    /**
     * Incidência por disciplina e assunto numa banca e período, pelo resumo do banco central. Questões iguais no mesmo
     * concurso contam uma vez.
     * @return array{questoes:int, cadernos:int, concursos:int, blocos:list<array{bloco:?string,n:int}>, anos:array{0:?int,1:?int}, linhas:list<array{disciplina:string, assunto:?string, n:int}>}
     */
    public function incidencia(string $banca, ?int $desde, ?string $disciplina, ?string $bloco = null): array
    {
        $params = [$banca];
        $onde = 'banca = ?';
        if ($desde !== null) { $onde .= ' and ano >= ?'; $params[] = $desde; }
        if ($disciplina !== null) { $onde .= ' and disciplina = ?'; $params[] = $disciplina; }
        if ($bloco !== null) { $onde .= ' and bloco = ?'; $params[] = $bloco; }
        $linhas = $this->db->query("select disciplina, nullif(assunto, '') as assunto, sum(questoes) as n from diztudo.acervo_incidencia
            where $onde group by disciplina, assunto order by n desc", $params);
        $tot = $this->db->one("select coalesce(sum(questoes), 0) as questoes, count(distinct evento) as concursos, min(ano) as de, max(ano) as ate
            from diztudo.acervo_incidencia where $onde", $params);
        $cad = $this->db->one("select count(*) as n from diztudo.acervo_arquivos a where a.questoes_status = 'classificado'
            and a.evento in (select distinct evento from diztudo.acervo_incidencia where $onde) and a.banca = ?", array_merge($params, [$banca]));
        $porBloco = $this->db->query("select nullif(bloco, '') as bloco, sum(questoes) as n from diztudo.acervo_incidencia where $onde group by bloco order by n desc", $params);
        return ['questoes' => (int)($tot['questoes'] ?? 0), 'cadernos' => (int)($cad['n'] ?? 0), 'concursos' => (int)($tot['concursos'] ?? 0),
            'blocos' => array_map(fn($l) => ['bloco' => $l['bloco'], 'n' => (int)$l['n']], $porBloco),
            'anos' => [$tot['de'] !== null ? (int)$tot['de'] : null, $tot['ate'] !== null ? (int)$tot['ate'] : null],
            'linhas' => array_map(fn($l) => ['disciplina' => (string)$l['disciplina'], 'assunto' => $l['assunto'], 'n' => (int)$l['n']], $linhas)];
    }

    /** Pesos dos assuntos de uma disciplina no período (fração das questões classificadas), pelo resumo. @return array<string,float> */
    public function pesosAssuntos(string $banca, string $disciplina, ?int $desde): array
    {
        $params = [$banca, $disciplina];
        $filtro = '';
        if ($desde !== null) { $filtro = ' and ano >= ?'; $params[] = $desde; }
        $linhas = $this->db->query("select assunto, sum(questoes) as n from diztudo.acervo_incidencia
            where banca = ? and disciplina = ? and assunto <> '' $filtro group by assunto", $params);
        $total = array_sum(array_map(fn($l) => (int)$l['n'], $linhas));
        $r = [];
        foreach ($linhas as $l) $r[(string)$l['assunto']] = $total ? (int)$l['n'] / $total : 0.0;
        return $r;
    }
}
