<?php
declare(strict_types=1);

namespace DizTudo\Repository;

use DizTudo\Infra\Db\Database;

/**
 * Leitura das views de resumo da migração 028 (mv_incidencia_orgao, mv_incidencia_cargo, mv_edital_disciplinas,
 * mv_edital_assuntos). As views são atualizadas por diztudo.atualizar_resumos(); aqui só se lê.
 */
final class ResumosRepository
{
    private const LIMITE_LISTA = 60;

    public function __construct(private readonly Database $db)
    {
    }

    /** @param array{tipo:string, banca:?string, orgao:?int, cargo:?string, disciplina:?string, busca:?string} $f */
    public function consultar(array $f): array
    {
        return match ($f['tipo']) {
            'orgaos' => $f['orgao'] !== null ? $this->porOrgao($f['orgao'], $f['banca'], $f['disciplina']) : ['lista' => $this->orgaos($f['banca'], $f['busca'])],
            'cargos' => $f['cargo'] !== null ? $this->porCargo($f['cargo'], $f['banca'], $f['disciplina']) : ['lista' => $this->cargos($f['banca'], $f['busca'])],
            'editais' => $this->editais($f['banca'], $f['disciplina']),
        };
    }

    /** Órgãos com questões classificadas, os que têm mais questões primeiro. */
    public function orgaos(?string $banca, ?string $busca): array
    {
        [$onde, $p] = $this->filtro($banca);
        if ($busca !== null) { $onde .= " and (o.nome ilike ? or o.sigla ilike ?)"; $p[] = '%' . $busca . '%'; $p[] = '%' . $busca . '%'; }
        $linhas = $this->db->query("select m.orgao_id, coalesce(o.nome, 'Órgão não identificado') as nome, o.sigla, o.uf,
                sum(m.questoes) as questoes, max(m.concursos) as concursos, min(m.de) as de, max(m.ate) as ate
              from diztudo.mv_incidencia_orgao m left join diztudo.orgaos o on o.id = m.orgao_id
             where $onde group by m.orgao_id, o.nome, o.sigla, o.uf order by sum(m.questoes) desc limit " . self::LIMITE_LISTA, $p);
        return array_map(fn($l) => ['id' => (int)$l['orgao_id'], 'nome' => (string)$l['nome'], 'sigla' => $l['sigla'], 'uf' => $l['uf'],
            'questoes' => (int)$l['questoes'], 'concursos' => (int)$l['concursos'], 'anos' => self::anos($l)], $linhas);
    }

    public function porOrgao(int $orgao, ?string $banca, ?string $disciplina): array
    {
        [$onde, $p] = $this->filtro($banca, 'orgao_id = ?', [$orgao], $disciplina);
        $o = $this->db->one('select nome, sigla, uf from diztudo.orgaos where id = ?', [$orgao]);
        return ['orgao' => $o ? ['id' => $orgao] + $o : ['id' => $orgao, 'nome' => 'Órgão não identificado']] + $this->linhas('mv_incidencia_orgao', $onde, $p);
    }

    /** Cargos com questões classificadas (pela chave do cargo, que junta grafias diferentes do mesmo nome). */
    public function cargos(?string $banca, ?string $busca): array
    {
        [$onde, $p] = $this->filtro($banca);
        if ($busca !== null) { $onde .= ' and (cargo_nome ilike ? or cargo_chave ilike ?)'; $p[] = '%' . $busca . '%'; $p[] = '%' . $busca . '%'; }
        $linhas = $this->db->query("select cargo_chave, mode() within group (order by cargo_nome) as nome, sum(questoes) as questoes,
                max(concursos) as concursos, min(de) as de, max(ate) as ate
              from diztudo.mv_incidencia_cargo where $onde group by cargo_chave order by sum(questoes) desc limit " . self::LIMITE_LISTA, $p);
        return array_map(fn($l) => ['chave' => (string)$l['cargo_chave'], 'nome' => (string)$l['nome'], 'questoes' => (int)$l['questoes'],
            'concursos' => (int)$l['concursos'], 'anos' => self::anos($l)], $linhas);
    }

    public function porCargo(string $chave, ?string $banca, ?string $disciplina): array
    {
        [$onde, $p] = $this->filtro($banca, 'cargo_chave = ?', [$chave], $disciplina);
        $n = $this->db->one("select mode() within group (order by cargo_nome) as nome from diztudo.mv_incidencia_cargo where cargo_chave = ?", [$chave]);
        return ['cargo' => ['chave' => $chave, 'nome' => $n['nome'] ?? $chave]] + $this->linhas('mv_incidencia_cargo', $onde, $p);
    }

    /** O que os editais estruturados pedem: por disciplina e bloco; com a disciplina, os assuntos dela. */
    public function editais(?string $banca, ?string $disciplina): array
    {
        [$onde, $p] = $this->filtro($banca);
        $tot = $this->db->one("select count(distinct arquivo_id) as editais, count(distinct concurso_id) as concursos, count(*) as cargos
              from diztudo.edital_cargos ec where (?::text is null or exists (select 1 from diztudo.acervo_arquivos a where a.id = ec.arquivo_id and a.banca = ?))",
            [$banca, $banca]);
        $r = ['editais' => (int)($tot['editais'] ?? 0), 'concursos' => (int)($tot['concursos'] ?? 0), 'cargos' => (int)($tot['cargos'] ?? 0)];
        if ($disciplina === null) {
            $linhas = $this->db->query("select disciplina, bloco, sum(editais) as editais, sum(concursos) as concursos, sum(cargos) as cargos,
                    round(avg(questoes_media), 1) as questoes_media, min(de) as de, max(ate) as ate
                  from diztudo.mv_edital_disciplinas where $onde group by disciplina, bloco order by sum(cargos) desc, disciplina", $p);
            return $r + ['linhas' => array_map(fn($l) => ['disciplina' => (string)$l['disciplina'], 'bloco' => $l['bloco'] === '' ? null : $l['bloco'],
                'editais' => (int)$l['editais'], 'concursos' => (int)$l['concursos'], 'cargos' => (int)$l['cargos'],
                'questoesMedia' => $l['questoes_media'] !== null ? (float)$l['questoes_media'] : null, 'anos' => self::anos($l)], $linhas)];
        }
        $onde .= ' and disciplina = ?';
        $p[] = $disciplina;
        $linhas = $this->db->query("select assunto, sum(topicos) as topicos, sum(editais) as editais, sum(concursos) as concursos, sum(cargos) as cargos
              from diztudo.mv_edital_assuntos where $onde group by assunto order by sum(cargos) desc, assunto", $p);
        return $r + ['disciplina' => $disciplina, 'linhas' => array_map(fn($l) => ['assunto' => $l['assunto'] === '' ? null : (string)$l['assunto'],
            'topicos' => (int)$l['topicos'], 'editais' => (int)$l['editais'], 'concursos' => (int)$l['concursos'], 'cargos' => (int)$l['cargos']], $linhas)];
    }

    /** Linhas de incidência (disciplina, assunto) de uma view, com os totais. */
    private function linhas(string $view, string $onde, array $p): array
    {
        $linhas = $this->db->query("select disciplina, nullif(assunto, '') as assunto, sum(questoes) as n, max(concursos) as concursos, min(de) as de, max(ate) as ate
              from diztudo.$view where $onde group by disciplina, assunto order by sum(questoes) desc", $p);
        $de = $ate = null;
        foreach ($linhas as $l) {
            if ($l['de'] !== null) $de = $de === null ? (int)$l['de'] : min($de, (int)$l['de']);
            if ($l['ate'] !== null) $ate = $ate === null ? (int)$l['ate'] : max($ate, (int)$l['ate']);
        }
        return ['questoes' => array_sum(array_map(fn($l) => (int)$l['n'], $linhas)),
            'concursos' => $linhas ? max(array_map(fn($l) => (int)$l['concursos'], $linhas)) : 0, 'anos' => [$de, $ate],
            'linhas' => array_map(fn($l) => ['disciplina' => (string)$l['disciplina'], 'assunto' => $l['assunto'], 'n' => (int)$l['n']], $linhas)];
    }

    /** @return array{0:string, 1:array} */
    private function filtro(?string $banca, string $base = 'true', array $p = [], ?string $disciplina = null): array
    {
        $onde = $base;
        if ($banca !== null) { $onde .= ' and banca = ?'; $p[] = $banca; }
        if ($disciplina !== null) { $onde .= ' and disciplina = ?'; $p[] = $disciplina; }
        return [$onde, $p];
    }

    private static function anos(array $l): array
    {
        return [$l['de'] !== null ? (int)$l['de'] : null, $l['ate'] !== null ? (int)$l['ate'] : null];
    }
}
