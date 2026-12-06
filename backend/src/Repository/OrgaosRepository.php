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

    /** @return array{lidos:int, com_orgao:int, concursos_novos:int, orgaos_juntados:int} */
    public function preencher(int $limite = 1000): array
    {
        $r = ['lidos' => 0, 'com_orgao' => 0, 'concursos_novos' => 0, 'orgaos_juntados' => 0];
        $eventos = $this->db->query('select id, banca, codigo, nome, nome_abreviado, ano, cargos from diztudo.acervo_eventos
            where orgao_lido_em is null and id is not null order by id limit ?', [$limite]);
        if (!$eventos) return $r;
        $lidos = [];
        $pai = [];   // conjuntos de apelidos (union-find): apelidos do mesmo evento são do mesmo órgão
        $achar = function (string $a) use (&$pai, &$achar): string { if (($pai[$a] ?? $a) === $a) return $a; return $pai[$a] = $achar($pai[$a]); };
        $dados = [];  // apelido => [nome, sigla, uf] do primeiro evento que o trouxe
        foreach ($eventos as $e) {
            $o = RegrasOrgaos::doConcurso((string)$e['banca'], $e['nome'], $e['nome_abreviado'], is_string($e['cargos']) ? $e['cargos'] : null);
            $ap = $o['orgao'] !== null ? array_keys(RegrasOrgaos::apelidos($o['orgao'], $o['sigla'], $o['uf'])) : [];
            foreach ($ap as $k => $a) {
                $pai[$a] ??= $a;
                $dados[$a] ??= [$o['orgao'], $o['sigla'], $o['uf'], RegrasOrgaos::apelidos($o['orgao'], $o['sigla'], $o['uf'])[$a]];
                if ($k > 0) { $x = $achar($ap[0]); $y = $achar($a); if ($x !== $y) $pai[$y] = $x; }
            }
            $lidos[] = ['e' => $e, 'apelidos' => $ap, 'cargos' => $o['cargos']];
        }
        // apelidos já conhecidos
        $conhecidos = [];
        if ($pai) foreach ($this->db->query('select apelido, orgao_id from diztudo.orgao_apelidos where apelido = any(?::text[])', [self::lista(array_keys($pai))]) as $l) {
            $conhecidos[$l['apelido']] = (int)$l['orgao_id'];
        }
        // cada conjunto: o órgão conhecido; dois conhecidos no mesmo conjunto são o mesmo órgão (junta no menor número)
        $grupos = [];
        foreach (array_keys($pai) as $a) $grupos[$achar($a)][] = $a;
        $idDoGrupo = [];
        $novos = [];
        foreach ($grupos as $raiz => $aps) {
            $ids = array_values(array_unique(array_filter(array_map(fn($a) => $conhecidos[$a] ?? null, $aps))));
            sort($ids);
            if ($ids) {
                foreach (array_slice($ids, 1) as $outro) { $this->mesclar($ids[0], $outro); $r['orgaos_juntados']++; }
                $idDoGrupo[$raiz] = $ids[0];
            } else {
                // representante: o apelido de nome mais longo (o nome por extenso, quando houver)
                $nomes = array_values(array_filter($aps, fn($a) => $dados[$a][3] === 'nome'));
                usort($nomes, fn($x, $y) => strlen($y) <=> strlen($x));
                $rep = $nomes[0] ?? $aps[0];
                $novos[$raiz] = [$dados[$rep][0], $dados[$rep][1], $dados[$rep][2], $rep];
            }
        }
        if ($novos) {
            foreach (array_chunk($novos, 300, true) as $parte) {
                $v = []; $p = [];
                foreach ($parte as [$nome, $sigla, $uf, $chave]) { $v[] = '(?, ?, ?, ?)'; array_push($p, mb_substr((string)$nome, 0, 300), $sigla, $uf, $chave); }
                $porChave = [];
                foreach ($this->db->query('insert into diztudo.orgaos (nome, sigla, uf, chave) values ' . implode(', ', $v)
                    . ' on conflict (chave) do update set chave = excluded.chave returning id, chave', $p) as $l) $porChave[$l['chave']] = (int)$l['id'];
                foreach ($parte as $raiz => $n) $idDoGrupo[$raiz] = $porChave[$n[3]];
            }
        }
        // todos os apelidos ligados ao seu órgão
        $linhas = [];
        foreach ($grupos as $raiz => $aps) foreach ($aps as $a) if (!isset($conhecidos[$a])) $linhas[] = [$a, $idDoGrupo[$raiz], $dados[$a][3]];
        foreach (array_chunk($linhas, 500) as $parte) {
            $v = []; $p = [];
            foreach ($parte as [$a, $id, $origem]) { $v[] = '(?, ?::int, ?)'; array_push($p, $a, $id, $origem); }
            $this->db->execute('insert into diztudo.orgao_apelidos (apelido, orgao_id, origem) values ' . implode(', ', $v) . ' on conflict (apelido) do nothing', $p);
        }
        $idOrgao = [];
        foreach ($lidos as $k => $l) {
            $org = $l['apelidos'] ? ($idDoGrupo[$achar($l['apelidos'][0])] ?? null) : null;
            $lidos[$k]['orgao'] = $org;
            $lidos[$k]['concurso'] = RegrasOrgaos::chaveConcurso((string)$l['e']['banca'], (string)$l['e']['codigo'], (int)$l['e']['id'], $org,
                $l['e']['ano'] !== null ? (int)$l['e']['ano'] : null);
        }
        $lidos = array_values($lidos);
        // concursos: um por chave (banca + chave), com o nome do primeiro evento
        $conc = [];
        foreach ($lidos as $l) {
            $k = $l['e']['banca'] . '|' . $l['concurso'];
            $conc[$k] ??= [(string)$l['e']['banca'], $l['concurso'], $l['orgao'],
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
            array_push($p, (int)$l['e']['id'], $l['orgao'], $idConc[$l['e']['banca'] . '|' . $l['concurso']] ?? null);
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

    /**
     * Junta dois órgãos que se descobriu serem o mesmo: apelidos, eventos e concursos passam para $manter; concursos
     * agrupados da mesma banca e ano viram um só. As famílias contam concursos pelo número, então seguem certas.
     */
    public function mesclar(int $manter, int $remover): void
    {
        if ($manter === $remover) return;
        // leituras antes das escritas (o banco por HTTP só aceita escritas acumuladas na transação)
        $dele = $this->db->query("select id, banca, ano from diztudo.concursos where orgao_id = ? and chave like 'o:%'", [$remover]);
        $meus = [];
        foreach ($this->db->query("select id, banca, ano from diztudo.concursos where orgao_id = ? and chave like 'o:%'", [$manter]) as $c) $meus[$c['banca'] . '|' . $c['ano']] = (int)$c['id'];
        $db = $this->db;
        $db->transaction(function () use ($db, $manter, $remover, $dele, $meus) {
            $db->execute('update diztudo.orgao_apelidos set orgao_id = ? where orgao_id = ?', [$manter, $remover]);
            foreach ($dele as $c) {
                $destino = $meus[$c['banca'] . '|' . $c['ano']] ?? null;
                if ($destino !== null) {
                    $db->execute('update diztudo.acervo_eventos set concurso_id = ? where concurso_id = ?', [$destino, (int)$c['id']]);
                    $db->execute('update diztudo.familia_concursos set concurso_id = ? where concurso_id = ?', [$destino, (int)$c['id']]);
                    $db->execute('delete from diztudo.concursos where id = ?', [(int)$c['id']]);
                } else {
                    $db->execute('update diztudo.concursos set orgao_id = ?, chave = ? where id = ?', [$manter, "o:$manter:{$c['ano']}", (int)$c['id']]);
                }
            }
            $db->execute('update diztudo.concursos set orgao_id = ? where orgao_id = ?', [$manter, $remover]);
            $db->execute('update diztudo.acervo_eventos set orgao_id = ? where orgao_id = ?', [$manter, $remover]);
            $db->execute('delete from diztudo.orgaos where id = ?', [$remover]);
        });
    }

    /** Cadastra à mão um apelido para um órgão (caso que as regras não pegam); se o apelido já era de outro órgão, junta os dois. */
    public function apelidar(int $orgaoId, string $nome): void
    {
        $a = RegrasOrgaos::compacta($nome);
        if ($a === '') return;
        $atual = $this->db->one('select orgao_id from diztudo.orgao_apelidos where apelido = ?', [$a]);
        if ($atual && (int)$atual['orgao_id'] !== $orgaoId) { $this->mesclar(min($orgaoId, (int)$atual['orgao_id']), max($orgaoId, (int)$atual['orgao_id'])); return; }
        $this->db->execute("insert into diztudo.orgao_apelidos (apelido, orgao_id, origem) values (?, ?, 'manual') on conflict (apelido) do nothing", [$a, $orgaoId]);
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
        return '{' . implode(',', array_map(fn($x) => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], (string)$x) . '"', $l)) . '}';
    }
}
