<?php
declare(strict_types=1);

namespace DizTudo\Application;

use DizTudo\Domain\RegrasBases;
use DizTudo\Infra\Db\BasesQuestoes;
use DizTudo\Infra\Db\Database;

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
            foreach ($b['bancas'] as $banca) {
                $eventos = $principal->query(
                    'select evento, max(ano) as ano from (select evento, ano from diztudo.acervo_questoes where banca = ? and ano <= ?
                       union select evento, ano from diztudo.acervo_itens where banca = ? and ano <= ?) x group by evento order by evento',
                    [$banca, $limite, $banca, $limite]);
                foreach ($eventos as $e) {
                    if (time() >= $fim) { $log('rotação: tempo esgotado, continua na próxima vez'); return $r; }
                    $destino = $this->bases->paraGravar($banca, (int)$e['ano']);
                    if ($destino === null || $destino[1] === $principal) { $r['falhas'][] = "{$e['evento']}: sem base auxiliar configurada"; continue; }
                    try {
                        [$q, $i] = $this->moverConcurso($banca, (string)$e['evento'], $principal, $destino[0], $destino[1]);
                        $r['concursos']++;
                        $r['questoes'] += $q;
                        $r['itens'] += $i;
                        $log("rotação: {$banca}/{$e['evento']} ({$e['ano']}) foi para {$destino[0]}: $q questões, $i itens");
                    } catch (\Throwable $x) {
                        $r['falhas'][] = "{$e['evento']}: " . $x->getMessage();
                        $log("rotação: {$banca}/{$e['evento']} não foi movido: " . $x->getMessage());
                    }
                }
            }
        }
        return $r;
    }

    /** Copia, confere e só então apaga da origem. @return array{0:int,1:int} questões e itens movidos */
    public function moverConcurso(string $banca, string $evento, Database $origem, string $destinoId, Database $destino): array
    {
        $questoes = $origem->query('select arquivo_id, numero, banca, evento, ano, hash, disciplina, assunto, bloco from diztudo.acervo_questoes
            where banca = ? and evento = ? order by arquivo_id, numero', [$banca, $evento]);
        $itens = $origem->query("select i.arquivo_id, i.numero, i.banca, i.evento, i.ano, i.hash, i.disciplina, i.assunto, i.bloco, i.enunciado,
                i.alternativas::text as alternativas, i.contexto, i.gabarito, i.busca, i.familia, b.hash as base_hash, b.texto as base_texto
              from diztudo.acervo_itens i left join diztudo.acervo_bases b on b.id = i.base_id
             where i.banca = ? and i.evento = ? order by i.arquivo_id, i.numero", [$banca, $evento]);
        // 1. cópia (idempotente: pode ser refeita se a anterior parou no meio)
        $destino->transaction(function () use ($destino, $questoes) {
            foreach (array_chunk($questoes, 100) as $lote) {
                $v = [];
                $p = [];
                foreach ($lote as $q) { $v[] = '(?, ?, ?, ?, ?, ?, ?, ?, ?)'; array_push($p, $q['arquivo_id'], $q['numero'], $q['banca'], $q['evento'], $q['ano'], $q['hash'], $q['disciplina'], $q['assunto'], $q['bloco']); }
                $destino->execute('insert into diztudo.acervo_questoes (arquivo_id, numero, banca, evento, ano, hash, disciplina, assunto, bloco) values ' . implode(', ', $v)
                    . ' on conflict (arquivo_id, numero) do update set hash = excluded.hash, disciplina = excluded.disciplina, assunto = excluded.assunto, ano = excluded.ano, bloco = excluded.bloco', $p);
            }
        });
        $baseIds = [];
        foreach ($itens as $i) {
            if ($i['base_hash'] === null || isset($baseIds[$i['base_hash']])) continue;
            $destino->execute('insert into diztudo.acervo_bases (hash, texto) values (?, ?) on conflict (hash) do nothing', [$i['base_hash'], $i['base_texto']]);
            $baseIds[$i['base_hash']] = (string)$destino->one('select id from diztudo.acervo_bases where hash = ?', [$i['base_hash']])['id'];
        }
        $destino->transaction(function () use ($destino, $itens, $baseIds) {
            foreach (array_chunk($itens, 25) as $lote) {
                $v = [];
                $p = [];
                foreach ($lote as $i) {
                    $v[] = '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?, ?, ?, ?, ?, ?)';
                    array_push($p, $i['arquivo_id'], $i['numero'], $i['banca'], $i['evento'], $i['ano'], $i['hash'], $i['disciplina'], $i['assunto'], $i['enunciado'],
                        $i['alternativas'], $i['contexto'], $i['base_hash'] !== null ? $baseIds[$i['base_hash']] : null, $i['gabarito'], $i['busca'], $i['familia'], $i['bloco']);
                }
                $destino->execute('insert into diztudo.acervo_itens (arquivo_id, numero, banca, evento, ano, hash, disciplina, assunto, enunciado, alternativas,
                    contexto, base_id, gabarito, busca, familia, bloco) values ' . implode(', ', $v) . ' on conflict (arquivo_id, numero) do update
                    set gabarito = excluded.gabarito, familia = excluded.familia, assunto = excluded.assunto, base_id = excluded.base_id, bloco = excluded.bloco', $p);
            }
        });
        // 2. conferência: mesmas linhas, mesmo conteúdo, nas duas bases
        foreach (['acervo_questoes' => self::SOMA_QUESTOES, 'acervo_itens' => self::SOMA_ITENS] as $tabela => $soma) {
            $a = $origem->one($soma, [$banca, $evento]);
            $b = $destino->one($soma, [$banca, $evento]);
            if (($a['n'] ?? null) !== ($b['n'] ?? null) || ($a['h'] ?? null) !== ($b['h'] ?? null)) {
                throw new \RuntimeException("conferência de $tabela falhou (origem {$a['n']}, destino {$b['n']}); nada foi apagado");
            }
        }
        // 3. o central passa a apontar para o destino; 4. só então apaga da origem
        $arquivos = array_values(array_unique(array_merge(array_column($questoes, 'arquivo_id'), array_column($itens, 'arquivo_id'))));
        if ($arquivos) $this->central->execute('update diztudo.acervo_arquivos set questoes_base = ? where id = any(?::bigint[])', [$destinoId, '{' . implode(',', $arquivos) . '}']);
        $origem->transaction(function () use ($origem, $banca, $evento) {
            $origem->execute('delete from diztudo.acervo_itens where banca = ? and evento = ?', [$banca, $evento]);
            $origem->execute('delete from diztudo.acervo_questoes where banca = ? and evento = ?', [$banca, $evento]);
            $origem->execute('delete from diztudo.acervo_bases b where not exists (select 1 from diztudo.acervo_itens i where i.base_id = b.id)');
        });
        return [count($questoes), count($itens)];
    }

    private const SOMA_QUESTOES = "select count(*) as n, md5(coalesce(string_agg(arquivo_id || ':' || numero || ':' || hash || ':' || coalesce(disciplina, '')
        || ':' || coalesce(assunto, '') || ':' || coalesce(ano::text, '') || ':' || coalesce(bloco, ''), '|' order by arquivo_id, numero), '')) as h
        from diztudo.acervo_questoes where banca = ? and evento = ?";
    private const SOMA_ITENS = "select count(*) as n, md5(coalesce(string_agg(i.arquivo_id || ':' || i.numero || ':' || i.hash || ':' || md5(i.enunciado)
        || ':' || md5(i.alternativas::text) || ':' || coalesce(i.gabarito, '') || ':' || coalesce(i.familia::text, '') || ':' || coalesce(md5(b.texto), '') || ':' || coalesce(i.bloco, ''),
        '|' order by i.arquivo_id, i.numero), '')) as h
        from diztudo.acervo_itens i left join diztudo.acervo_bases b on b.id = i.base_id where i.banca = ? and i.evento = ?";
}
