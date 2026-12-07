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
        foreach ($this->db->query('select disciplina, codigo, nome from diztudo.assuntos where ativo order by disciplina, ordem, codigo') as $l) {
            $a[(string)$l['disciplina']][(string)$l['codigo']] = (string)$l['nome'];
        }
        return [$d, $a];
    }

    /** Catálogo de navegação: folhas canônicas e referências, sem alterar a classificação. */
    public function navegacao(): array
    {
        $disciplinas = [];
        foreach ($this->db->query('select codigo, nome from diztudo.disciplinas where ativa order by ordem, codigo') as $l) {
            $disciplinas[$l['codigo']] = $l['nome'];
        }
        $assuntos = $this->db->query('select disciplina_exibicao, disciplina_canonica, assunto_canonico, nome, grupo, referencia, contexto
            from diztudo.catalogo_assuntos order by disciplina_exibicao, grupo, ordem, nome');
        return ['disciplinas' => $disciplinas, 'assuntos' => $assuntos];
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
