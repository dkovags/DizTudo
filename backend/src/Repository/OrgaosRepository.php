<?php
declare(strict_types=1);

namespace DizTudo\Repository;

use DizTudo\Domain\RegrasOrgaos;
use DizTudo\Infra\Db\Database;

/**
 * Preenche órgão, concurso e cargos dos eventos do catálogo (migração 017), aos poucos: a cada rodada do despachante, os
 * eventos ainda não lidos. Marca o evento como lido mesmo sem reconhecer o órgão, para não repetir. Eventos por cargo
 * (agregador) do mesmo órgão e ano ficam no mesmo concurso; as famílias de questões contam concursos, e não eventos.
 */
final class OrgaosRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /** @return array{lidos:int, com_orgao:int, concursos_novos:int} */
    public function preencher(int $limite = 1000): array
    {
        $r = ['lidos' => 0, 'com_orgao' => 0, 'concursos_novos' => 0];
        $eventos = $this->db->query('select id, banca, codigo, nome, nome_abreviado, ano, cargos from diztudo.acervo_eventos
            where orgao_lido_em is null and id is not null order by id limit ?', [$limite]);
        if (!$eventos) return $r;
        $orgaos = [];      // chave => [nome, sigla, uf]
        $lidos = [];
        foreach ($eventos as $e) {
            $o = RegrasOrgaos::doConcurso((string)$e['banca'], $e['nome'], $e['nome_abreviado'], is_string($e['cargos']) ? $e['cargos'] : null);
            $chaveOrgao = $o['orgao'] !== null ? RegrasOrgaos::chave($o['orgao']) : '';
            if ($chaveOrgao !== '') $orgaos[$chaveOrgao] ??= [$o['orgao'], $o['sigla'], $o['uf']];
            $ano = $e['ano'] !== null ? (int)$e['ano'] : null;
            $lidos[] = ['e' => $e, 'orgao' => $chaveOrgao !== '' ? $chaveOrgao : null, 'cargos' => $o['cargos'],
                'concurso' => RegrasOrgaos::chaveConcurso((string)$e['banca'], (string)$e['codigo'], (int)$e['id'], $chaveOrgao !== '' ? $o['orgao'] : null, $ano)];
        }
        // órgãos: inclui os novos e lê o id de todos
        $idOrgao = [];
        if ($orgaos) {
            $v = []; $p = [];
            foreach ($orgaos as $ch => [$nome, $sigla, $uf]) { $v[] = '(?, ?, ?, ?)'; array_push($p, mb_substr((string)$nome, 0, 300), $sigla, $uf, $ch); }
            $this->db->execute('insert into diztudo.orgaos (nome, sigla, uf, chave) values ' . implode(', ', $v) . ' on conflict (chave) do nothing', $p);
            foreach ($this->db->query('select id, chave from diztudo.orgaos where chave = any(?::text[])', [self::lista(array_keys($orgaos))]) as $l) $idOrgao[$l['chave']] = (int)$l['id'];
        }
        // concursos: um por chave (banca + chave), com o nome do primeiro evento
        $conc = [];
        foreach ($lidos as $l) {
            $k = $l['e']['banca'] . '|' . $l['concurso'];
            $conc[$k] ??= [(string)$l['e']['banca'], $l['concurso'], $l['orgao'] !== null ? ($idOrgao[$l['orgao']] ?? null) : null,
                $l['e']['ano'] !== null ? (int)$l['e']['ano'] : null, self::nomeConcurso($l)];
        }
        $v = []; $p = [];
        foreach ($conc as [$banca, $chave, $org, $ano, $nome]) { $v[] = '(?, ?, ?::int, ?::smallint, ?)'; array_push($p, $banca, $chave, $org, $ano, $nome); }
        $novos = $this->db->query('insert into diztudo.concursos (banca, chave, orgao_id, ano, nome) values ' . implode(', ', $v)
            . ' on conflict (banca, chave) do nothing returning id', $p);
        $r['concursos_novos'] = count($novos);
        $idConc = [];
        foreach ($this->db->query('select id, banca, chave from diztudo.concursos where banca || \'|\' || chave = any(?::text[])', [self::lista(array_keys($conc))]) as $l) {
            $idConc[$l['banca'] . '|' . $l['chave']] = (int)$l['id'];
        }
        // eventos: órgão, concurso e marca de lido, numa consulta só
        $v = []; $p = [];
        foreach ($lidos as $l) {
            $v[] = '(?::int, ?::int, ?::int)';
            array_push($p, (int)$l['e']['id'], $l['orgao'] !== null ? ($idOrgao[$l['orgao']] ?? null) : null, $idConc[$l['e']['banca'] . '|' . $l['concurso']] ?? null);
            if ($l['orgao'] !== null) $r['com_orgao']++;
        }
        $this->db->execute('update diztudo.acervo_eventos e set orgao_id = v.orgao, concurso_id = v.concurso, orgao_lido_em = now()
            from (values ' . implode(', ', $v) . ') as v(id, orgao, concurso) where e.id = v.id', $p);
        // cargos do catálogo
        $linhas = [];
        foreach ($lidos as $l) {
            foreach ($l['cargos'] as $c) {
                $ch = RegrasOrgaos::chave($c);
                if ($ch !== '') $linhas[(int)$l['e']['id'] . '|' . $ch] = [(int)$l['e']['id'], mb_substr($c, 0, 300), $ch];
            }
        }
        foreach (array_chunk(array_values($linhas), 300) as $parte) {
            $v = []; $p = [];
            foreach ($parte as [$ev, $nome, $ch]) { $v[] = "(?::int, ?, ?, 'catalogo')"; array_push($p, $ev, $nome, $ch); }
            $this->db->execute('insert into diztudo.cargos (evento_id, nome, chave, origem) values ' . implode(', ', $v) . ' on conflict (evento_id, chave) do nothing', $p);
        }
        $r['lidos'] = count($lidos);
        return $r;
    }

    /** Nome do concurso: o órgão e o ano, para os agrupados; o nome do evento, para os demais. */
    private static function nomeConcurso(array $l): string
    {
        if (str_starts_with($l['concurso'], 'o:')) {
            $o = RegrasOrgaos::doConcurso((string)$l['e']['banca'], $l['e']['nome'])['orgao'];
            return mb_substr(trim(mb_strtoupper((string)$l['e']['banca']) . ' – ' . $o . ' – ' . $l['e']['ano']), 0, 300);
        }
        return mb_substr((string)$l['e']['nome'], 0, 300);
    }

    /** Lista para "= any(?::text[])", com aspas. @param list<string> $l */
    private static function lista(array $l): string
    {
        return '{' . implode(',', array_map(fn($x) => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $x) . '"', $l)) . '}';
    }
}
