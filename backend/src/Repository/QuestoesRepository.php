<?php
declare(strict_types=1);

namespace DizTudo\Repository;

use DizTudo\Domain\RegrasQuestoes;
use DizTudo\Infra\Db\Database;

/** Questões separadas dos cadernos e classificadas por disciplina e assunto. */
final class QuestoesRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /** Cadernos a separar e classificar: provas objetivas com texto, das bancas do piloto, os mais recentes primeiro. */
    public function cadernos(int $n): array
    {
        $bancas = implode(', ', array_map(fn($b) => "'$b'", RegrasQuestoes::BANCAS_PILOTO));
        return $this->db->query(
            "select a.id, a.banca, a.evento, a.descricao, e.ano from diztudo.acervo_arquivos a
               join diztudo.acervo_eventos e on e.banca = a.banca and e.codigo = a.evento
             where a.banca in ($bancas) and a.tipo = 'prova_objetiva' and a.status = 'extraido'
               and a.questoes_status is null and a.questoes_tentativas < 3
             order by e.ano desc nulls last, a.id desc limit ?", [$n]);
    }

    /** Classificações já feitas no mesmo concurso (questão repetida em cadernos de cargos diferentes). @return array<string, array> hash => classificação */
    public function conhecidas(string $banca, string $evento): array
    {
        $r = [];
        foreach ($this->db->query('select hash, disciplina, assunto from diztudo.acervo_questoes where banca = ? and evento = ? and disciplina is not null',
            [$banca, $evento]) as $l) $r[$l['hash']] = ['disciplina' => $l['disciplina'], 'assunto' => $l['assunto']];
        return $r;
    }

    /** Grava as questões de um caderno e marca o caderno como classificado (tudo ou nada). */
    public function gravar(array $caderno, array $questoes): void
    {
        $db = $this->db;
        $db->transaction(function () use ($db, $caderno, $questoes) {
            $db->execute('delete from diztudo.acervo_questoes where arquivo_id = ?', [$caderno['id']]);
            foreach (array_chunk($questoes, 50) as $lote) {
                $valores = [];
                $params = [];
                foreach ($lote as $q) {
                    $valores[] = '(?, ?, ?, ?, ?, ?, ?, ?)';
                    array_push($params, $caderno['id'], $q['n'], $caderno['banca'], $caderno['evento'], $caderno['ano'], $q['hash'], $q['disciplina'], $q['assunto']);
                }
                $db->execute('insert into diztudo.acervo_questoes (arquivo_id, numero, banca, evento, ano, hash, disciplina, assunto) values ' . implode(', ', $valores), $params);
            }
            $db->execute("update diztudo.acervo_arquivos set questoes_status = 'classificado', questoes = ? where id = ?", [count($questoes), $caderno['id']]);
        });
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
     * Incidência por disciplina e assunto numa banca e período. Questões iguais no mesmo concurso contam uma vez.
     * @return array{questoes:int, cadernos:int, concursos:int, anos:array{0:?int,1:?int}, linhas:list<array{disciplina:string, assunto:?string, n:int}>}
     */
    public function incidencia(string $banca, ?int $desde, ?string $disciplina): array
    {
        $params = [$banca];
        $onde = 'banca = ? and disciplina is not null';
        if ($desde !== null) { $onde .= ' and ano >= ?'; $params[] = $desde; }
        if ($disciplina !== null) { $onde .= ' and disciplina = ?'; $params[] = $disciplina; }
        $linhas = $this->db->query(
            "select disciplina, assunto, count(*) as n from (select distinct on (evento, hash) evento, hash, disciplina, assunto
               from diztudo.acervo_questoes where $onde) q group by disciplina, assunto order by n desc", $params);
        $tot = $this->db->one("select count(distinct (evento, hash)) as questoes, count(distinct arquivo_id) as cadernos,
            count(distinct evento) as concursos, min(ano) as de, max(ano) as ate from diztudo.acervo_questoes where $onde", $params);
        return ['questoes' => (int)($tot['questoes'] ?? 0), 'cadernos' => (int)($tot['cadernos'] ?? 0), 'concursos' => (int)($tot['concursos'] ?? 0),
            'anos' => [$tot['de'] !== null ? (int)$tot['de'] : null, $tot['ate'] !== null ? (int)$tot['ate'] : null],
            'linhas' => array_map(fn($l) => ['disciplina' => (string)$l['disciplina'], 'assunto' => $l['assunto'], 'n' => (int)$l['n']], $linhas)];
    }
}
