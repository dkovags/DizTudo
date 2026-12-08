<?php
declare(strict_types=1);

namespace DizTudo\Application;

use DizTudo\Domain\RegrasBases;
use DizTudo\Infra\Db\BasesQuestoes;
use DizTudo\Infra\Db\Database;
use DizTudo\Repository\FamiliasRepository;

/**
 * Manutenção das bases de questões:
 *  - medir(): tamanho de cada base, gravado no registro do central, com alerta acima de 850 MB (limite do projeto: 1 GB);
 *  - rotacionar(): a base principal com janela (Cebraspe, 10 anos) passa para a auxiliar os concursos que saíram da
 *    janela. Para cada concurso: copia classificação, questões e textos-base; confere por contagem e soma de verificação;
 *    só então aponta os cadernos para a auxiliar no central e apaga da principal. Se a conferência falhar, não apaga nada.
 */
final class BasesService
{
    public const ALERTA_MB = 850;

    public function __construct(private readonly Database $central, private readonly BasesQuestoes $bases, private readonly ?int $anoAtual = null)
    {
    }

    /** @return array<string, int> base => MB */
    public function medir(callable $log): array
    {
        $r = [];
        foreach ($this->bases->todas() as $id => $db) {
            $mb = (int)round((int)($db->one('select pg_database_size(current_database()) as b')['b'] ?? 0) / 1048576);
            $this->central->execute('update diztudo.questoes_bases set tamanho_mb = ?, medido_em = now() where id = ?', [$mb, $id]);
            if ($mb >= self::ALERTA_MB) $log("ATENÇÃO: base de questões $id com $mb MB (alerta em " . self::ALERTA_MB . ' MB; limite 1 GB)');
            $r[$id] = $mb;
        }
        return $r;
    }

    /** @return array{concursos:int, questoes:int, itens:int, falhas:list<string>} */
    public function rotacionar(callable $log, int $limiteSegundos = 600): array
    {
        $fim = time() + $limiteSegundos;
        $ano = $this->anoAtual ?? (int)date('Y');
        $r = ['concursos' => 0, 'questoes' => 0, 'itens' => 0, 'falhas' => []];
        foreach ($this->bases->registro() as $b) {
            if ($b['papel'] !== 'principal' || !$b['janela_anos']) continue;
            $principal = $this->bases->db($b['id']);
            if (!$principal) continue;
            $limite = RegrasBases::limiteJanela((int)$b['janela_anos'], $ano);
            // por concurso (bancas/005): os cadernos de todos os cargos do concurso vão juntos
            $eventos = $principal->query('select banca, concurso_id as evento_id, max(ano) as ano from diztudo.cadernos
                where banca = any(?::text[]) group by banca, concurso_id having max(ano) <= ? order by concurso_id', ['{' . implode(',', $b['bancas']) . '}', $limite]);
            foreach ($eventos as $e) {
                if (time() >= $fim) { $log('rotação: tempo esgotado, continua na próxima vez'); return $r; }
                $destino = $this->bases->paraGravar((string)$e['banca'], (int)$e['ano']);
                if ($destino === null || $destino[1] === $principal) { $r['falhas'][] = "{$e['evento_id']}: sem base auxiliar configurada"; continue; }
                try {
                    [$q, $i] = $this->moverConcurso((string)$e['banca'], (int)$e['evento_id'], $principal, $destino[0], $destino[1]);
                    $r['concursos']++;
                    $r['questoes'] += $q;
                    $r['itens'] += $i;
                    $log("rotação: concurso {$e['evento_id']} ({$e['banca']}, {$e['ano']}) foi para {$destino[0]}: $q questões, $i com texto");
                } catch (\Throwable $x) {
                    $r['falhas'][] = "{$e['evento_id']}: " . $x->getMessage();
                    $log("rotação: concurso {$e['evento_id']} não foi movido: " . $x->getMessage());
                }
            }
        }
        return $r;
    }

    /** Copia, confere e só então apaga da origem. @return array{0:int,1:int} questões e questões com texto movidas */
    public function moverConcurso(string $banca, int $concursoId, Database $origem, string $destinoId, Database $destino): array
    {
        $eventoId = $concursoId;   // nome antigo: as consultas abaixo são todas pelo concurso
        $cadernos = $origem->query('select arquivo_id, banca, evento_id, concurso_id, ano, cargo_id, data_prova, taxonomia_versao from diztudo.cadernos
            where concurso_id = ? order by arquivo_id', [$concursoId]);
        $questoes = $origem->query('select q.arquivo_id, q.numero, q.hash, k.disciplina, k.assunto, k.fonte as classificacao_fonte, q.bloco, q.tipo, t.questao_id is not null as tem_texto,
                t.enunciado, t.alternativas::text as alternativas, t.contexto, gd.resposta as gd, gp.resposta as gp, gs.resposta as gs, t.familia, b.hash as base_hash, b.texto as base_texto
              from diztudo.questoes q left join diztudo.questoes_texto t on t.questao_id = q.id left join diztudo.textos_base b on b.id = t.base_id
              left join diztudo.gabarito_definitivo gd on gd.questao_id = q.id left join diztudo.gabarito_preliminar gp on gp.questao_id = q.id
              left join diztudo.gabarito_sem_indicacao gs on gs.questao_id = q.id left join diztudo.classificacoes k on k.questao_id = q.id
             where q.concurso_id = ? order by q.arquivo_id, q.numero', [$concursoId]);
        // 1. cópia (idempotente: pode ser refeita se a anterior parou no meio)
        $baseIds = [];
        foreach ($questoes as $q) {
            if ($q['base_hash'] === null || isset($baseIds[$q['base_hash']])) continue;
            $destino->execute('insert into diztudo.textos_base (hash, texto) values (?, ?) on conflict (hash) do nothing', [$q['base_hash'], $q['base_texto']]);
            $baseIds[$q['base_hash']] = (string)$destino->one('select id from diztudo.textos_base where hash = ?', [$q['base_hash']])['id'];
        }
        $destino->transaction(function () use ($destino, $cadernos, $questoes, $eventoId) {   // questões e classificação
            foreach ($cadernos as $c) {
                $destino->execute('insert into diztudo.cadernos (arquivo_id, banca, evento_id, concurso_id, ano, cargo_id, data_prova, taxonomia_versao)
                    values (?, ?, ?, ?, ?, ?, ?::date, ?)
                    on conflict (arquivo_id) do update set banca = excluded.banca, evento_id = excluded.evento_id, concurso_id = excluded.concurso_id,
                      ano = excluded.ano, cargo_id = excluded.cargo_id, data_prova = excluded.data_prova, taxonomia_versao = excluded.taxonomia_versao',
                    [$c['arquivo_id'], $c['banca'], $c['evento_id'], $c['concurso_id'], $c['ano'], $c['cargo_id'], $c['data_prova'], $c['taxonomia_versao']]);
            }
            foreach (array_chunk($questoes, 100) as $lote) {
                $v = [];
                $p = [];
                foreach ($lote as $q) { $v[] = '(?, ?, ?, ?, ?, ?)'; array_push($p, $q['arquivo_id'], $eventoId, $q['numero'], $q['hash'], $q['bloco'], $q['tipo'] ?? null); }
                $destino->execute('insert into diztudo.questoes (arquivo_id, concurso_id, numero, hash, bloco, tipo) values ' . implode(', ', $v)
                    . ' on conflict (arquivo_id, numero) do update set hash = excluded.hash, bloco = excluded.bloco, tipo = excluded.tipo', $p);
            }
            // classificação (bancas/009), na mesma transação
            $cls = array_values(array_filter($questoes, fn($q) => $q['disciplina'] !== null));
            foreach (array_chunk($cls, 200) as $lote) {
                $destino->execute('insert into diztudo.classificacoes (questao_id, disciplina, assunto, fonte)
                    select q.id, x.d, x.s, x.f from jsonb_to_recordset(?::jsonb) as x(a bigint, n smallint, d text, s text, f text)
                    join diztudo.questoes q on q.arquivo_id = x.a and q.numero = x.n
                    on conflict (questao_id) do update set disciplina = excluded.disciplina, assunto = excluded.assunto, fonte = excluded.fonte',
                    [json_encode(array_map(fn($q) => ['a' => (int)$q['arquivo_id'], 'n' => (int)$q['numero'], 'd' => $q['disciplina'], 's' => $q['assunto'],
                        'f' => $q['classificacao_fonte'] ?? 'desconhecida'], $lote), JSON_THROW_ON_ERROR)]);
            }
        });
        $comTexto = array_values(array_filter($questoes, fn($q) => in_array($q['tem_texto'], [true, 't', 'true', '1'], true)));
        foreach (array_chunk($comTexto, 25) as $lote) {
            $json = json_encode(array_map(fn($q) => ['a' => (int)$q['arquivo_id'], 'n' => (int)$q['numero'], 'e' => $q['enunciado'], 'al' => json_decode((string)$q['alternativas'], true) ?? [],
                'c' => $q['contexto'], 'b' => $q['base_hash'] !== null ? (int)$baseIds[$q['base_hash']] : null, 'gd' => $q['gd'], 'gp' => $q['gp'], 'gs' => $q['gs'],
                'f' => $q['familia'] !== null ? (int)$q['familia'] : null], $lote), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $destino->execute('insert into diztudo.questoes_texto (questao_id, enunciado, alternativas, contexto, base_id, familia)
                select q.id, x.e, x.al, x.c, x.b, x.f from jsonb_to_recordset(?::jsonb) as x(a bigint, n smallint, e text, al jsonb, c text, b bigint, f bigint)
                join diztudo.questoes q on q.arquivo_id = x.a and q.numero = x.n
                on conflict (questao_id) do update set familia = excluded.familia, base_id = excluded.base_id', [$json]);
            // gabaritos, cada fonte na sua tabela (bancas/008)
            $destino->query('select diztudo.gravar_gabarito(q.id, \'definitivo\', x.gd), diztudo.gravar_gabarito(q.id, \'preliminar\', x.gp),
                    diztudo.gravar_gabarito(q.id, \'gabarito\', x.gs)
                  from jsonb_to_recordset(?::jsonb) as x(a bigint, n smallint, gd text, gp text, gs text)
                  join diztudo.questoes q on q.arquivo_id = x.a and q.numero = x.n', [$json]);
        }
        // discursivas do concurso (bancas/006)
        $disc = $origem->query('select arquivo_id, banca, concurso_id, evento_id, cargo_id, ano, data_prova, numero, tipo, disciplina, assunto, enunciado,
            textos_apoio, linhas, padrao, padrao_arquivo_id, hash, taxonomia_versao from diztudo.discursivas where concurso_id = ? order by arquivo_id, numero', [$concursoId]);
        foreach (array_chunk($disc, 25) as $lote) {
            $destino->execute('insert into diztudo.discursivas (arquivo_id, banca, concurso_id, evento_id, cargo_id, ano, data_prova, numero, tipo, disciplina, assunto,
                    enunciado, textos_apoio, linhas, padrao, padrao_arquivo_id, hash, taxonomia_versao)
                select x.arquivo_id, x.banca, x.concurso_id, x.evento_id, x.cargo_id, x.ano, x.data_prova, x.numero, x.tipo, x.disciplina, x.assunto,
                    x.enunciado, x.textos_apoio, x.linhas, x.padrao, x.padrao_arquivo_id, x.hash, x.taxonomia_versao
                  from jsonb_populate_recordset(null::diztudo.discursivas, ?::jsonb) as x
                on conflict (arquivo_id, numero) do update set padrao = excluded.padrao, padrao_arquivo_id = excluded.padrao_arquivo_id',
                [json_encode($lote, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
        }
        // 2. conferência: mesmas linhas, mesmo conteúdo, nas duas bases
        foreach (['cadernos' => self::SOMA_CADERNOS, 'questoes' => self::SOMA_QUESTOES, 'questoes_texto' => self::SOMA_TEXTOS, 'discursivas' => self::SOMA_DISCURSIVAS] as $tabela => $soma) {
            $a = $origem->one($soma, [$eventoId]);
            $b = $destino->one($soma, [$eventoId]);
            if (($a['n'] ?? null) !== ($b['n'] ?? null) || ($a['h'] ?? null) !== ($b['h'] ?? null)) {
                throw new \RuntimeException("conferência de $tabela falhou (origem {$a['n']}, destino {$b['n']}); nada foi apagado");
            }
        }
        // 3. o central passa a apontar para o destino; 4. só então apaga da origem; 5. representantes das famílias mudaram de base
        $arquivos = array_column($cadernos, 'arquivo_id');
        if ($arquivos) $this->central->execute('update diztudo.fila_questoes set base = ? where arquivo_id = any(?::bigint[])', [$destinoId, '{' . implode(',', $arquivos) . '}']);
        $origem->transaction(function () use ($origem, $eventoId) {
            $origem->execute('delete from diztudo.cadernos where concurso_id = ?', [$eventoId]);
            $origem->execute('delete from diztudo.discursivas where concurso_id = ?', [$eventoId]);   // questões e textos saem em cascata
            $origem->execute('delete from diztudo.textos_base b where not exists (select 1 from diztudo.questoes_texto t where t.base_id = b.id)');
        });
        $familias = array_values(array_unique(array_filter(array_map(fn($q) => $q['familia'], $comTexto), fn($f) => $f !== null)));
        if ($familias) (new FamiliasRepository($this->central, $this->bases))->atualizar($banca, $familias);
        return [count($questoes), count($comTexto)];
    }

    private const SOMA_CADERNOS = "select count(*) as n, md5(coalesce(string_agg(arquivo_id || ':' || banca || ':' || coalesce(ano::text, '') || ':' || coalesce(cargo_id::text, '')
        || ':' || evento_id || ':' || coalesce(data_prova::text, '') || ':' || coalesce(taxonomia_versao, ''),
        '|' order by arquivo_id), '')) as h from diztudo.cadernos where concurso_id = ?";
    private const SOMA_QUESTOES = "select count(*) as n, md5(coalesce(string_agg(q.arquivo_id || ':' || q.numero || ':' || q.hash || ':' || coalesce(k.disciplina, '')
        || ':' || coalesce(k.assunto, '') || ':' || coalesce(q.bloco, ''), '|' order by q.arquivo_id, q.numero), '')) as h
        from diztudo.questoes q left join diztudo.classificacoes k on k.questao_id = q.id where q.concurso_id = ?";
    private const SOMA_TEXTOS = "select count(*) as n, md5(coalesce(string_agg(q.arquivo_id || ':' || q.numero || ':' || md5(t.enunciado) || ':' || md5(t.alternativas::text)
        || ':' || coalesce((select resposta from diztudo.gabarito_definitivo where questao_id = t.questao_id), '')
        || ':' || coalesce((select resposta from diztudo.gabarito_preliminar where questao_id = t.questao_id), '')
        || ':' || coalesce((select resposta from diztudo.gabarito_sem_indicacao where questao_id = t.questao_id), '')
        || ':' || coalesce(t.familia::text, '') || ':' || coalesce(md5(b.texto), ''),
        '|' order by q.arquivo_id, q.numero), '')) as h
        from diztudo.questoes q join diztudo.questoes_texto t on t.questao_id = q.id left join diztudo.textos_base b on b.id = t.base_id where q.concurso_id = ?";
    private const SOMA_DISCURSIVAS = "select count(*) as n, md5(coalesce(string_agg(arquivo_id || ':' || numero || ':' || hash || ':' || tipo || ':' || md5(enunciado)
        || ':' || coalesce(md5(padrao), ''), '|' order by arquivo_id, numero), '')) as h from diztudo.discursivas where concurso_id = ?";
}
