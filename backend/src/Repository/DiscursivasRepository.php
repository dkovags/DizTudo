<?php
declare(strict_types=1);

namespace DizTudo\Repository;

use DizTudo\Domain\RegrasQuestoes;
use DizTudo\Infra\Db\Database;
use DizTudo\Infra\Db\Json;

/**
 * Questões discursivas (redação, estudo de caso, peça, questão) nas bases das bancas (bancas/006), cada uma com o padrão
 * de resposta da banca quando houver. Como nas objetivas, a mesma discursiva em cadernos de cargos diferentes do mesmo
 * concurso fica uma vez só (pelo hash). O separador das provas discursivas é a etapa seguinte; aqui ficam a gravação e a
 * leitura.
 */
final class DiscursivasRepository
{
    public const TIPOS = ['redacao', 'estudo_caso', 'peca', 'questao'];

    /**
     * Grava as discursivas de uma prova (substitui as anteriores do mesmo arquivo). Devolve quantas ficaram gravadas.
     * @param array{id:int|string, banca:string, concurso_id:int|string, evento_id:int|string, cargo_id?:int|string|null, ano?:int|string|null, data_prova?:?string} $prova
     * @param list<array{n:int, tipo:string, enunciado:string, textos_apoio?:?string, linhas?:?int, disciplina?:?string, assunto?:?string}> $itens
     */
    public function gravar(array $prova, array $itens, Database $base): int
    {
        $itens = array_values(array_filter($itens, fn($q) => in_array($q['tipo'] ?? '', self::TIPOS, true) && trim((string)($q['enunciado'] ?? '')) !== ''));
        $base->execute('delete from diztudo.discursivas where arquivo_id = ?', [$prova['id']]);
        if (!$itens) return 0;
        $json = Json::codificar(array_map(fn($q) => [
            'n' => (int)$q['n'], 't' => $q['tipo'], 'e' => mb_substr((string)$q['enunciado'], 0, 20000),
            'a' => isset($q['textos_apoio']) && $q['textos_apoio'] !== '' ? mb_substr((string)$q['textos_apoio'], 0, 20000) : null,
            'l' => isset($q['linhas']) ? (int)$q['linhas'] : null, 'd' => $q['disciplina'] ?? null, 's' => $q['assunto'] ?? null,
            'h' => RegrasQuestoes::hash((string)$q['enunciado']),
        ], $itens));
        return (int)($base->one(
            'with ins as (
               insert into diztudo.discursivas (arquivo_id, banca, concurso_id, evento_id, cargo_id, ano, data_prova, numero, tipo, disciplina, assunto,
                                                enunciado, textos_apoio, linhas, hash, taxonomia_versao)
               select ?, ?, ?, ?, ?, ?, ?::date, x.n, x.t, x.d, x.s, x.e, x.a, x.l, x.h, ?
                 from jsonb_to_recordset(?::jsonb) as x(n smallint, t text, e text, a text, l smallint, d text, s text, h text)
                where not exists (select 1 from diztudo.discursivas o where o.concurso_id = ? and o.hash = x.h and o.arquivo_id <> ?)
               on conflict (arquivo_id, numero) do nothing returning 1)
             select count(*) as n from ins',
            [$prova['id'], $prova['banca'], (int)$prova['concurso_id'], (int)$prova['evento_id'], $prova['cargo_id'] ?? null, $prova['ano'] ?? null,
             $prova['data_prova'] ?? null, RegrasQuestoes::versaoTaxonomia(), $json, (int)$prova['concurso_id'], $prova['id']])['n'] ?? 0);
    }

    /**
     * Liga o padrão de resposta da banca às discursivas do concurso, pelo número da questão.
     * @param array<int,string> $padroes número => texto do padrão
     */
    public function definirPadrao(Database $base, int $concursoId, string $arquivoPadraoId, array $padroes): int
    {
        if (!$padroes) return 0;
        $json = Json::codificar(array_map(fn($n, $t) => ['n' => (int)$n, 'p' => mb_substr($t, 0, 30000)], array_keys($padroes), array_values($padroes)));
        return (int)($base->one(
            'with upd as (
               update diztudo.discursivas d set padrao = x.p, padrao_arquivo_id = ?
                 from jsonb_to_recordset(?::jsonb) as x(n smallint, p text)
                where d.concurso_id = ? and d.numero = x.n returning 1)
             select count(*) as n from upd', [$arquivoPadraoId, $json, $concursoId])['n'] ?? 0);
    }

    /** Discursivas de uma banca e disciplina, as mais recentes primeiro. */
    public function listar(Database $base, string $banca, ?string $disciplina, int $limite = 20): array
    {
        $params = [$banca];
        $filtro = '';
        if ($disciplina !== null) { $filtro = ' and disciplina = ?'; $params[] = $disciplina; }
        $params[] = $limite;
        return $base->query("select id, concurso_id, ano, numero, tipo, disciplina, assunto, enunciado, textos_apoio, linhas, padrao
            from diztudo.discursivas where banca = ? $filtro order by ano desc nulls last, concurso_id desc, arquivo_id, numero limit ?", $params);
    }
}
