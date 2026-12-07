<?php
declare(strict_types=1);

namespace DizTudo\Repository;

use DizTudo\Infra\Db\Database;

/** Disciplinas e assuntos (diztudo.disciplinas e diztudo.assuntos, migração 015). */
final class TaxonomiaRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /** @return array{0:array<string,string>,1:array<string,array<string,string>>} disciplinas (código => nome) e assuntos */
    public function carregar(): array
    {
        $d = [];
        foreach ($this->db->query('select codigo, nome from diztudo.disciplinas where ativa order by ordem, codigo') as $l) $d[(string)$l['codigo']] = (string)$l['nome'];
        $a = [];
        $metadados = [];
        $aliases = [];
        $estrutura = $this->db->one("select to_regclass('diztudo.assunto_alias')::text as tabela");
        $colunas = empty($estrutura['tabela']) ? 'pai, null as nivel, 1 as elegivel' : 'pai, nivel, elegivel::int as elegivel';
        foreach ($this->db->query("select disciplina, codigo, nome, $colunas from diztudo.assuntos where ativo order by disciplina, ordem, codigo") as $l) {
            $a[(string)$l['disciplina']][(string)$l['codigo']] = (string)$l['nome'];
            $metadados[$l['disciplina']][$l['codigo']] = ['pai' => $l['pai'], 'nivel' => $l['nivel'], 'elegivel' => (bool)(int)$l['elegivel']];
        }
        if (!empty($estrutura['tabela'])) {
            foreach ($this->db->query('select * from diztudo.assunto_alias order by alias_disciplina,alias_codigo') as $l) {
                $meta = $metadados[$l['canonico_disciplina']][$l['canonico_codigo']] ?? null;
                if ($meta === null) continue;
                $a[$l['alias_disciplina']][$l['alias_codigo']] = $l['nome'];
                $metadados[$l['alias_disciplina']][$l['alias_codigo']] = [
                    'pai' => $l['pai'], 'nivel' => $l['pai'] === null ? 1 : 2, 'elegivel' => $meta['elegivel'],
                ];
                $aliases[$l['alias_disciplina']][$l['alias_codigo']] = [$l['canonico_disciplina'], $l['canonico_codigo']];
            }
        }
        return [$d, $a, $metadados, $aliases];
    }

    /** Para reconhecer o nome que o edital dá à disciplina. @return array<string, array{nome:string, apelidos:list<string>}> */
    public function paraReconhecer(): array
    {
        $r = [];
        foreach ($this->db->query("select codigo, nome, array_to_string(apelidos, '|') as apelidos from diztudo.disciplinas where ativa") as $l) {
            $r[(string)$l['codigo']] = ['nome' => (string)$l['nome'], 'apelidos' => array_values(array_filter(explode('|', (string)$l['apelidos'])))];
        }
        return $r;
    }
}
