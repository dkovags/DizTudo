<?php
declare(strict_types=1);

namespace DizTudo\Repository;

use DizTudo\Domain\RegrasQuestoes;
use DizTudo\Infra\Db\BasesQuestoes;
use DizTudo\Infra\Db\Database;
use DizTudo\Infra\Db\Json;
use DizTudo\Infra\Db\ErroBanco;

/**
 * Questões separadas dos cadernos e classificadas por disciplina e assunto. A classificação fica na base da banca
 * (cadernos e questoes); o banco central guarda o arquivo (acervo_arquivos), o resumo de incidência por concurso
 * (acervo_incidencia) e a view materializada por ano (mv_incidencia_ano), que o gráfico e os pesos do caderno leem
 * sem acordar as bases, e o uso diário da IA.
 */
final class QuestoesRepository
{
    public function __construct(private readonly Database $db, private readonly ?BasesQuestoes $bases = null)
    {
    }

    /** Cadernos a separar e classificar: provas objetivas com texto, das bancas do piloto com base configurada. */
    public function cadernos(int $n, ?string $arquivoId = null): array
    {
        $bancas = array_values(array_intersect(RegrasQuestoes::BANCAS_PILOTO, $this->bases?->bancasConfiguradas() ?? []));
        if (!$bancas) return [];
        $lista = implode(', ', array_map(fn($b) => "'$b'", $bancas));
        $porArquivo = $arquivoId !== null ? 'and a.id = ?' : '';
        return $this->db->query(
            "select a.id, a.banca, a.evento, e.id as evento_id, e.concurso_id, k.data_prova, a.descricao, a.nome_arquivo, e.ano, q.formato, q.nivel, q.situacao
               from diztudo.acervo_arquivos a
               join diztudo.acervo_eventos e on e.banca = a.banca and e.codigo = a.evento
               join diztudo.concursos k on k.id = e.concurso_id
               join diztudo.fila_texto t on t.arquivo_id = a.id and t.situacao = 'extraido'
               join diztudo.fila_questoes q on q.arquivo_id = a.id
             where a.banca in ($lista) and a.tipo = 'prova_objetiva'
               -- só depois da etapa de separação (SeparacaoService); carregado: já na base, falta a classificação
               and q.situacao in ('separado', 'carregado') and q.tentativas < 3
               $porArquivo
             order by e.ano desc nulls last, a.id desc limit ?", $arquivoId === null ? [$n] : [$arquivoId, $n]);
    }

    /**
     * Cadernos separados a carregar nas bases sem IA (texto, gabarito e as classificações prontas), de todas as bancas com
     * base registrada. Primeiro os concursos-alvo do Diego (Câmara dos Deputados, secretarias de saúde do DF e de Alagoas,
     * Secretaria de Educação do DF), depois dos mais recentes para os mais antigos.
     */
    public function paraCarregar(int $n, ?array $soBancas = null): array
    {
        $bancas = $this->bases?->bancasConfiguradas() ?? [];
        if ($soBancas !== null) $bancas = array_values(array_intersect($bancas, $soBancas));
        if (!$bancas) return [];
        return $this->db->query(
            "select a.id, a.banca, a.evento, e.id as evento_id, e.concurso_id, k.data_prova, a.descricao, a.nome_arquivo, e.ano, q.formato, q.nivel, q.situacao
               from diztudo.acervo_arquivos a
               join diztudo.acervo_eventos e on e.banca = a.banca and e.codigo = a.evento
               join diztudo.concursos k on k.id = e.concurso_id
               join diztudo.fila_texto t on t.arquivo_id = a.id and t.situacao = 'extraido'
               join diztudo.fila_questoes q on q.arquivo_id = a.id
             where a.banca = any(?::text[]) and a.tipo = 'prova_objetiva' and q.situacao = 'separado' and q.tentativas < 3
             order by case when a.evento ~* '^(cd_|cdeputados)' or e.nome ~* 'c[âa]mara dos deputados' then 1
                           when a.evento ~* '^(ses_df|sesau_al)' or e.nome ~* 'sa[úu]de do distrito federal' then 2
                           when a.evento ~* '^see_.*df|seedf' or e.nome ~* 'educa[çc][ãa]o do distrito federal' then 3 else 9 end,
                      e.ano desc nulls last, a.id desc limit ?", ['{' . implode(',', $bancas) . '}', $n]);
    }

    /**
     * Cadernos já carregados com classificações prontas gravadas depois da última atualização deles (as que o Claude grava
     * de hora em hora em classificacoes_prontas), para aplicá-las sem IA.
     */
    public function carregadosComProntas(int $n, ?array $soBancas = null): array
    {
        $bancas = $this->bases?->bancasConfiguradas() ?? [];
        if ($soBancas !== null) $bancas = array_values(array_intersect($bancas, $soBancas));
        if (!$bancas || !$this->db->one("select to_regclass('diztudo.classificacoes_prontas')::text as t")['t']) return [];
        return $this->db->query(
            "select a.id, a.banca, a.evento, e.id as evento_id, e.concurso_id, k.data_prova, a.descricao, a.nome_arquivo, e.ano, q.formato, q.nivel, q.situacao
               from diztudo.acervo_arquivos a
               join diztudo.acervo_eventos e on e.banca = a.banca and e.codigo = a.evento
               join diztudo.concursos k on k.id = e.concurso_id
               join diztudo.fila_questoes q on q.arquivo_id = a.id
             where a.banca = any(?::text[]) and q.situacao = 'carregado'
               and exists (select 1 from diztudo.acervo_arquivos o
                             join diztudo.classificacoes_prontas p on p.arquivo_id = o.id
                            where o.banca = a.banca and o.evento = a.evento
                              and p.criado_em > coalesce(q.atualizado_em, '-infinity'))
             order by a.id limit ?", ['{' . implode(',', $bancas) . '}', $n]);
    }

    /** Disciplinas predominantes dos tópicos do edital do cargo ou concurso. */
    public function disciplinasProvaveis(int $concurso, ?int $cargo): array
    {
        if (!$this->db->one("select to_regclass('diztudo.edital_topico_assuntos')::text as tabela")['tabela']) return [];
        return array_column($this->db->query("select l.disciplina from diztudo.edital_cargos e
            join diztudo.edital_blocos b on b.cargo_id=e.id join diztudo.edital_conteudos c on c.bloco_id=b.id
            join diztudo.edital_topicos t on t.conteudo_id=c.id join diztudo.edital_topico_assuntos l on l.topico_id=t.id
            where l.ativo and e.concurso_id=? and (?::bigint is null or e.cargo_id=?)
            group by l.disciplina order by count(distinct t.id) desc,l.disciplina limit 3", [$concurso,$cargo,$cargo]), 'disciplina');
    }

    /** Classificações já feitas no mesmo concurso (questão repetida em cadernos de cargos diferentes). @return array<string, array> hash => classificação */
    public function conhecidas(Database $base, int $concursoId): array
    {
        $r = [];
        foreach ($base->query('select q.hash, k.disciplina, k.assunto from diztudo.questoes q join diztudo.classificacoes k on k.questao_id = q.id
            where q.concurso_id = ?', [$concursoId]) as $l) {
            $r[$l['hash']] = ['disciplina' => $l['disciplina'], 'assunto' => $l['assunto']];
        }
        return $r;
    }

    /**
     * Classificações prontas do banco central (migração 040) para estes hashes. Sem a tabela, nenhuma.
     * @param list<string> $hashes
     * @return array<string, array{disciplina:string, assunto:?string, fonte:string}>
     */
    public function prontas(array $hashes): array
    {
        $hashes = array_values(array_filter($hashes, fn($h) => is_string($h) && preg_match('/^[0-9a-f]{16}$/D', $h)));
        if (!$hashes) return [];
        try {
            $linhas = $this->db->query('select hash, disciplina, assunto, fonte from diztudo.classificacoes_prontas where hash = any(?::text[])',
                ['{' . implode(',', $hashes) . '}']);
        } catch (ErroBanco $e) {
            if ($e->sqlstate === '42P01') return [];   // tabela ainda não criada
            throw $e;
        }
        $r = [];
        foreach ($linhas as $l) $r[(string)$l['hash']] = ['disciplina' => (string)$l['disciplina'], 'assunto' => $l['assunto'] !== null ? (string)$l['assunto'] : null, 'fonte' => (string)$l['fonte']];
        return $r;
    }

    /**
     * Grava o caderno e as questões na base, atualiza o resumo de incidência do concurso e marca o caderno como
     * classificado no banco central. Se o central falhar depois da base, o caderno volta para a fila e a regravação
     * na base substitui a anterior.
     */
    public function gravar(array $caderno, array $questoes, string $baseId, Database $base, string $situacao = 'classificado', bool $resumo = true): void
    {
        $concursoId = (int)$caderno['concurso_id'];
        $base->transaction(function () use ($base, $caderno, $questoes, $concursoId) {
            $base->execute('insert into diztudo.cadernos (arquivo_id, banca, evento_id, concurso_id, ano, cargo_id, data_prova, taxonomia_versao, formato, nivel, modelo_ia)
                values (?, ?, ?, ?, ?, ?, ?::date, ?, ?, ?, ?)
                on conflict (arquivo_id) do update set banca = excluded.banca, evento_id = excluded.evento_id, concurso_id = excluded.concurso_id,
                  ano = excluded.ano, cargo_id = excluded.cargo_id, data_prova = excluded.data_prova, taxonomia_versao = excluded.taxonomia_versao,
                  formato = excluded.formato, nivel = excluded.nivel, modelo_ia = excluded.modelo_ia, gravado_em = now()',
                [$caderno['id'], $caderno['banca'], (int)$caderno['evento_id'], $concursoId, $caderno['ano'], $caderno['cargo_id'] ?? null,
                 $caderno['data_prova'] ?? null, RegrasQuestoes::versaoTaxonomia(), $caderno['formato'] ?? null, $caderno['nivel'] ?? null,
                 $caderno['modelo_ia'] ?? null]);
            $base->execute('delete from diztudo.questoes where arquivo_id = ?', [$caderno['id']]);
            foreach (array_chunk($questoes, 200) as $lote) {
                $valores = [];
                $params = [];
                foreach ($lote as $q) {
                    $valores[] = '(?, ?, ?, ?, ?, ?)';
                    array_push($params, $caderno['id'], $concursoId, $q['n'], $q['hash'], $q['bloco'] ?? null, $q['tipo'] ?? null);
                }
                $base->execute('insert into diztudo.questoes (arquivo_id, concurso_id, numero, hash, bloco, tipo) values ' . implode(', ', $valores), $params);
            }
            // classificação em tabela própria (bancas/009): só as que já têm disciplina
            $this->inserirClassificacoes($base, $caderno, $questoes);
        });
        // o resumo de incidência só conta questões classificadas: caderno carregado sem nenhuma não muda o resumo
        $refazer = $resumo;
        $resumo = $refazer ? $this->resumoDoConcurso($base, $concursoId) : [];
        $porCargo = $refazer ? $this->resumoPorCargo($base, $concursoId) : [];   // leituras antes da transação (neon_http)
        $db = $this->db;
        $db->transaction(function () use ($db, $caderno, $questoes, $baseId, $resumo, $porCargo, $concursoId, $situacao, $refazer) {
            if ($refazer) {
                $this->gravarResumo($db, (string)$caderno['banca'], $concursoId, $caderno['ano'] ?? null, $resumo);
                $this->gravarResumoCargo($db, (string)$caderno['banca'], $concursoId, $caderno['ano'] ?? null, $porCargo);
            }
            $db->execute("insert into diztudo.fila_questoes (arquivo_id, situacao, questoes, base) values (?, ?, ?, ?)
                on conflict (arquivo_id) do update set situacao = excluded.situacao, questoes = excluded.questoes, base = excluded.base, atualizado_em = now()",
                [$caderno['id'], $situacao, count($questoes), $baseId]);
        });
    }

    /**
     * Classificação de um caderno já carregado na base: preenche disciplina e assunto das questões pelo número e pelo hash
     * (sem apagar nem regravar, para os ids das questões continuarem os mesmos), refaz o resumo de incidência do concurso e
     * marca o caderno como classificado. Questão cujo hash não bate (separação mudou depois da carga) fica como estava.
     * @return int questões com classificação enviadas
     */
    public function atualizarClassificacao(array $caderno, array $questoes, string $baseId, Database $base, string $situacao = 'classificado'): int
    {
        $concursoId = (int)$caderno['concurso_id'];
        $linhas = array_values(array_filter($questoes, fn($q) => ($q['disciplina'] ?? null) !== null));
        // escritas só com execute: no banco por HTTP elas vão juntas, num lote transacional, no fim. A classificação vai para
        // a tabela própria (bancas/009): a questão em si não é atualizada
        $base->transaction(function () use ($base, $caderno, $linhas) {
            $this->inserirClassificacoes($base, $caderno, $linhas);
            $base->execute('update diztudo.cadernos set modelo_ia = ?, taxonomia_versao = ?, gravado_em = now() where arquivo_id = ?',
                [$caderno['modelo_ia'] ?? null, RegrasQuestoes::versaoTaxonomia(), $caderno['id']]);
        });
        $resumo = $this->resumoDoConcurso($base, $concursoId);
        $porCargo = $this->resumoPorCargo($base, $concursoId);
        $db = $this->db;
        $db->transaction(function () use ($db, $caderno, $questoes, $baseId, $resumo, $porCargo, $concursoId, $situacao) {
            $this->gravarResumo($db, (string)$caderno['banca'], $concursoId, $caderno['ano'] ?? null, $resumo);
            $this->gravarResumoCargo($db, (string)$caderno['banca'], $concursoId, $caderno['ano'] ?? null, $porCargo);
            $db->execute("update diztudo.fila_questoes set situacao = ?, questoes = ?, base = ?, atualizado_em = now() where arquivo_id = ?",
                [$situacao, count($questoes), $baseId, $caderno['id']]);
        });
        return count($linhas);
    }

    /**
     * Insere (ou troca) a classificação das questões do caderno que já têm disciplina, na tabela classificacoes (bancas/009),
     * casando pelo número e pelo hash. Só execute: dentro de transação, vai no lote. @param list<array> $questoes
     */
    private function inserirClassificacoes(Database $base, array $caderno, array $questoes): void
    {
        $linhas = array_values(array_filter($questoes, fn($q) => ($q['disciplina'] ?? null) !== null));
        foreach (array_chunk($linhas, 200) as $lote) {
            $json = Json::codificar(array_map(fn($q) => ['n' => (int)$q['n'], 'h' => (string)$q['hash'], 'd' => $q['disciplina'], 'a' => $q['assunto'] ?? null,
                'f' => mb_substr((string)($q['fonte'] ?? $caderno['modelo_ia'] ?? 'desconhecida'), 0, 80) ?: 'desconhecida'], $lote));
            $base->execute('insert into diztudo.classificacoes (questao_id, disciplina, assunto, fonte)
                select q.id, x.d, x.a, x.f from jsonb_to_recordset(?::jsonb) as x(n smallint, h text, d text, a text, f text)
                  join diztudo.questoes q on q.arquivo_id = ? and q.numero = x.n and q.hash = x.h
                on conflict (questao_id) do update set disciplina = excluded.disciplina, assunto = excluded.assunto, fonte = excluded.fonte, classificado_em = now()
                 where (diztudo.classificacoes.disciplina, diztudo.classificacoes.assunto) is distinct from (excluded.disciplina, excluded.assunto)',
                [$json, $caderno['id']]);
        }
    }

    /** Cargos do evento do caderno no central (do catálogo e dos editais), para achar o cargo do caderno. @return array<string,string> id => nome */
    public function cargosDoEvento(int $eventoId): array
    {
        $r = [];
        try {
            foreach ($this->db->query('select id, nome from diztudo.cargos where evento_id = ? order by id', [$eventoId]) as $l) $r[(string)$l['id']] = (string)$l['nome'];
        } catch (\Throwable) {
            return [];
        }
        return $r;
    }

    /** Questões distintas do concurso por disciplina, assunto e bloco, lidas da base. @return list<array{disciplina:string, assunto:string, bloco:string, n:int}> */
    public function resumoDoConcurso(Database $base, int $concursoId): array
    {
        return array_map(fn($l) => ['disciplina' => (string)$l['disciplina'], 'assunto' => (string)$l['assunto'], 'bloco' => (string)$l['bloco'], 'n' => (int)$l['n']], $base->query(
            "select k.disciplina, coalesce(k.assunto, '') as assunto, coalesce(q.bloco, '') as bloco, count(distinct q.hash) as n
               from diztudo.questoes q join diztudo.classificacoes k on k.questao_id = q.id
              where q.concurso_id = ? group by k.disciplina, coalesce(k.assunto, ''), coalesce(q.bloco, '')", [$concursoId]));
    }

    /**
     * Questões distintas do concurso por cargo do caderno (só cadernos com cargo reconhecido), com a chave e o nome do
     * cargo lidos do central. @return list<array{cargo_chave:string, cargo_nome:string, disciplina:string, assunto:string, bloco:string, n:int}>
     */
    public function resumoPorCargo(Database $base, int $concursoId): array
    {
        $linhas = $base->query("select c.cargo_id, k.disciplina, coalesce(k.assunto, '') as assunto, coalesce(q.bloco, '') as bloco,
                count(distinct q.hash) as n
              from diztudo.questoes q join diztudo.cadernos c on c.arquivo_id = q.arquivo_id join diztudo.classificacoes k on k.questao_id = q.id
             where q.concurso_id = ? and c.cargo_id is not null
             group by c.cargo_id, k.disciplina, coalesce(k.assunto, ''), coalesce(q.bloco, '')", [$concursoId]);
        if (!$linhas) return [];
        $ids = array_values(array_unique(array_map(fn($l) => (int)$l['cargo_id'], $linhas)));
        $cargos = [];
        foreach ($this->db->query('select id, nome, chave from diztudo.cargos where id = any(?::int[])', ['{' . implode(',', $ids) . '}']) as $k) {
            $cargos[(int)$k['id']] = ['chave' => (string)$k['chave'], 'nome' => (string)$k['nome']];
        }
        $r = [];
        foreach ($linhas as $l) {
            $k = $cargos[(int)$l['cargo_id']] ?? null;
            if ($k === null || $k['chave'] === '') continue;
            $chave = $k['chave'] . '|' . $l['disciplina'] . '|' . $l['assunto'] . '|' . $l['bloco'];
            $r[$chave] ??= ['cargo_chave' => $k['chave'], 'cargo_nome' => $k['nome'], 'disciplina' => (string)$l['disciplina'],
                'assunto' => (string)$l['assunto'], 'bloco' => (string)$l['bloco'], 'n' => 0];
            $r[$chave]['n'] += (int)$l['n'];   // dois cargos do concurso com a mesma chave somam
        }
        return array_values($r);
    }

    /** Substitui o resumo por cargo de um concurso no banco central (acervo_incidencia_cargo, migração 028). */
    public function gravarResumoCargo(Database $db, string $banca, int $concursoId, mixed $ano, array $resumo): void
    {
        $db->execute('delete from diztudo.acervo_incidencia_cargo where concurso_id = ?', [$concursoId]);
        foreach (array_chunk($resumo, 100) as $lote) {
            $valores = [];
            $params = [];
            foreach ($lote as $l) {
                $valores[] = '(?, ?, ?, ?, ?, ?, ?, ?, ?)';
                array_push($params, $banca, $concursoId, $l['cargo_chave'], mb_substr($l['cargo_nome'], 0, 300), $ano, $l['disciplina'], $l['assunto'], $l['bloco'], $l['n']);
            }
            $db->execute('insert into diztudo.acervo_incidencia_cargo (banca, concurso_id, cargo_chave, cargo_nome, ano, disciplina, assunto, bloco, questoes) values '
                . implode(', ', $valores), $params);
        }
    }

    /** Substitui o resumo de incidência de um concurso no banco central. */
    public function gravarResumo(Database $db, string $banca, int $concursoId, mixed $ano, array $resumo): void
    {
        $db->execute('delete from diztudo.acervo_incidencia where concurso_id = ?', [$concursoId]);
        foreach (array_chunk($resumo, 100) as $lote) {
            $valores = [];
            $params = [];
            foreach ($lote as $l) { $valores[] = '(?, ?, ?, ?, ?, ?, ?)'; array_push($params, $banca, $concursoId, $ano, $l['disciplina'], $l['assunto'], $l['bloco'] ?? '', $l['n']); }
            $db->execute('insert into diztudo.acervo_incidencia (banca, concurso_id, ano, disciplina, assunto, bloco, questoes) values ' . implode(', ', $valores), $params);
        }
    }

    /** Atualiza as views materializadas de resumo (no fim de cada rodada de classificação). */
    public function atualizarResumos(): void
    {
        $this->db->query('select diztudo.atualizar_resumos()');
    }

    public function marcar(string $id, string $status): void
    {
        $this->db->execute('insert into diztudo.fila_questoes (arquivo_id, situacao) values (?, ?)
            on conflict (arquivo_id) do update set situacao = excluded.situacao, atualizado_em = now()', [$id, $status]);
    }

    public function falhou(string $id): void
    {
        // a falha é da classificação: o caderno continua separado até a terceira tentativa
        $this->db->execute("insert into diztudo.fila_questoes (arquivo_id, situacao, tentativas) values (?, 'separado', 1)
            on conflict (arquivo_id) do update set tentativas = diztudo.fila_questoes.tentativas + 1, atualizado_em = now(),
              situacao = case when diztudo.fila_questoes.tentativas + 1 >= 3 then 'falhou' else 'separado' end", [$id]);
    }

    public function pedidosHoje(): int
    {
        return (int)($this->db->one('select pedidos from diztudo.acervo_uso_ia where dia = current_date')['pedidos'] ?? 0);
    }

    /** Soma os tokens de um pedido ao dia (migração 041); sem as colunas, não conta. */
    public function contarTokens(int $entrada, int $saida): void
    {
        try {
            $this->db->execute('insert into diztudo.acervo_uso_ia (dia, pedidos, tokens_entrada, tokens_saida) values (current_date, 0, ?, ?)
                on conflict (dia) do update set tokens_entrada = diztudo.acervo_uso_ia.tokens_entrada + excluded.tokens_entrada,
                tokens_saida = diztudo.acervo_uso_ia.tokens_saida + excluded.tokens_saida', [$entrada, $saida]);
        } catch (ErroBanco $e) {
            if ($e->sqlstate !== '42703') throw $e;
        }
    }

    public function contarPedido(): void
    {
        $this->db->execute('insert into diztudo.acervo_uso_ia (dia, pedidos) values (current_date, 1)
            on conflict (dia) do update set pedidos = diztudo.acervo_uso_ia.pedidos + 1');
    }

    /**
     * Incidência por disciplina e assunto numa banca e período. As linhas e os blocos vêm da view materializada
     * (agregada por ano); os totais, do resumo por concurso. Questões iguais no mesmo concurso contam uma vez.
     * @return array{questoes:int, cadernos:int, concursos:int, blocos:list<array{bloco:?string,n:int}>, anos:array{0:?int,1:?int}, linhas:list<array{disciplina:string, assunto:?string, n:int}>}
     */
    public function incidencia(string $banca, ?int $desde, ?string $disciplina, ?string $bloco = null): array
    {
        $params = [$banca];
        $onde = 'banca = ?';
        if ($desde !== null) { $onde .= ' and ano >= ?'; $params[] = $desde; }
        if ($disciplina !== null) { $onde .= ' and disciplina = ?'; $params[] = $disciplina; }
        if ($bloco !== null) { $onde .= ' and bloco = ?'; $params[] = $bloco; }
        $linhas = $this->db->query("select disciplina, nullif(assunto, '') as assunto, sum(questoes) as n from diztudo.mv_incidencia_ano
            where $onde group by disciplina, assunto order by n desc", $params);
        $porBloco = $this->db->query("select nullif(bloco, '') as bloco, sum(questoes) as n from diztudo.mv_incidencia_ano where $onde group by bloco order by n desc", $params);
        $tot = $this->db->one("select coalesce(sum(questoes), 0) as questoes, count(distinct concurso_id) as concursos, min(ano) as de, max(ano) as ate
            from diztudo.acervo_incidencia where $onde", $params);
        $cad = $this->db->one("select count(*) as n from diztudo.acervo_arquivos a join diztudo.acervo_eventos e on e.banca = a.banca and e.codigo = a.evento
            join diztudo.fila_questoes q on q.arquivo_id = a.id
            where q.situacao = 'classificado' and e.concurso_id in (select distinct concurso_id from diztudo.acervo_incidencia where $onde)", $params);
        return ['questoes' => (int)($tot['questoes'] ?? 0), 'cadernos' => (int)($cad['n'] ?? 0), 'concursos' => (int)($tot['concursos'] ?? 0),
            'blocos' => array_map(fn($l) => ['bloco' => $l['bloco'], 'n' => (int)$l['n']], $porBloco),
            'anos' => [$tot['de'] !== null ? (int)$tot['de'] : null, $tot['ate'] !== null ? (int)$tot['ate'] : null],
            'linhas' => array_map(fn($l) => ['disciplina' => (string)$l['disciplina'], 'assunto' => $l['assunto'], 'n' => (int)$l['n']], $linhas)];
    }

    /** Pesos dos assuntos de uma disciplina no período (fração das questões classificadas), pela view materializada. @return array<string,float> */
    public function pesosAssuntos(string $banca, string $disciplina, ?int $desde): array
    {
        $params = [$banca, $disciplina];
        $filtro = '';
        if ($desde !== null) { $filtro = ' and ano >= ?'; $params[] = $desde; }
        $linhas = $this->db->query("select assunto, sum(questoes) as n from diztudo.mv_incidencia_ano
            where banca = ? and disciplina = ? and assunto <> '' $filtro group by assunto", $params);
        $total = array_sum(array_map(fn($l) => (int)$l['n'], $linhas));
        $r = [];
        foreach ($linhas as $l) $r[(string)$l['assunto']] = $total ? (int)$l['n'] / $total : 0.0;
        return $r;
    }
}
