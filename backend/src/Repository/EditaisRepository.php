<?php
declare(strict_types=1);

namespace DizTudo\Repository;

use DizTudo\Domain\RegrasEdital;
use DizTudo\Infra\Db\Database;

/** Estrutura dos cargos dos editais do acervo (edital_cargos, edital_blocos, edital_conteudos). */
final class EditaisRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /** Estrutura já gravada para o edital e o cargo (pela chave do cargo), ou null. */
    public function buscar(string $arquivoId, string $cargo): ?array
    {
        $c = $this->db->one('select id, cargo from diztudo.edital_cargos where arquivo_id = ? and cargo_chave = ?', [$arquivoId, RegrasEdital::chaveCargo($cargo)]);
        if (!$c) return null;
        $blocos = [];
        foreach ($this->db->query("select b.id as bloco_id, b.bloco, b.nome_original as nome_bloco, b.questoes as questoes_bloco,
                c.disciplina, c.nome_original, c.questoes, c.topicos::text as topicos
              from diztudo.edital_blocos b join diztudo.edital_conteudos c on c.bloco_id = b.id
             where b.cargo_id = ? order by b.ordem, c.ordem", [$c['id']]) as $l) {
            $k = (string)$l['bloco_id'];
            $blocos[$k] ??= ['bloco' => $l['bloco'], 'nome_original' => $l['nome_bloco'], 'questoes' => $l['questoes_bloco'] !== null ? (int)$l['questoes_bloco'] : null, 'conteudos' => []];
            $blocos[$k]['conteudos'][] = ['disciplina' => $l['disciplina'], 'nome_original' => (string)$l['nome_original'],
                'questoes' => $l['questoes'] !== null ? (int)$l['questoes'] : null, 'topicos' => json_decode((string)$l['topicos'], true) ?: []];
        }
        return ['cargo' => (string)$c['cargo'], 'blocos' => array_values($blocos)];
    }

    /** Grava (ou substitui) a estrutura de um cargo. @param array{cargo:string, blocos:list<array>} $e saída de RegrasEdital::estrutura */
    public function gravar(string $arquivoId, array $e): void
    {
        $db = $this->db;
        $chave = RegrasEdital::chaveCargo($e['cargo']);
        $id = (string)($db->one("insert into diztudo.edital_cargos (arquivo_id, cargo, cargo_chave) values (?, ?, ?)
            on conflict (arquivo_id, cargo_chave) do update set cargo = excluded.cargo, atualizado_em = now() returning id", [$arquivoId, $e['cargo'], $chave])['id']);
        $db->execute('delete from diztudo.edital_blocos where cargo_id = ?', [$id]);
        foreach ($e['blocos'] as $i => $b) {
            $bid = (string)$db->one('insert into diztudo.edital_blocos (cargo_id, bloco, nome_original, questoes, ordem) values (?, ?, ?, ?, ?) returning id',
                [$id, $b['bloco'], $b['nome_original'], $b['questoes'], $i + 1])['id'];
            $valores = [];
            $params = [];
            foreach ($b['conteudos'] as $j => $c) {
                $valores[] = '(?, ?, ?, ?, ?::jsonb, ?)';
                array_push($params, $bid, $c['disciplina'], $c['nome_original'], $c['questoes'], json_encode($c['topicos'], JSON_UNESCAPED_UNICODE), $j + 1);
            }
            if ($valores) $db->execute('insert into diztudo.edital_conteudos (bloco_id, disciplina, nome_original, questoes, topicos, ordem) values ' . implode(', ', $valores), $params);
        }
    }
}
