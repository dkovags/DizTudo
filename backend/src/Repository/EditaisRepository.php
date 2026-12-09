<?php
declare(strict_types=1);

namespace DizTudo\Repository;

use DizTudo\Domain\RegrasEdital;
use DizTudo\Domain\RegrasOrgaos;
use DizTudo\Domain\RegrasQuestoes;
use DizTudo\Infra\Db\Database;

/** Estrutura dos cargos dos editais do acervo (edital_cargos, edital_blocos, edital_conteudos). */
final class EditaisRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Estrutura já gravada para o edital e o cargo (pela chave do cargo), ou null. O mesmo PDF costuma estar em vários
     * concursos (um arquivo por evento): sem estrutura no próprio arquivo, vale a de outro arquivo do mesmo documento.
     */
    public function buscar(string $arquivoId, string $cargo): ?array
    {
        $c = $this->db->one('select c.id, c.cargo from diztudo.edital_cargos c
             where c.cargo_chave = ? and (c.arquivo_id = ? or c.arquivo_id in (select x.id from diztudo.acervo_arquivos a
                   join diztudo.acervo_arquivos x on x.documento_id = a.documento_id where a.id = ?))
             order by (c.arquivo_id = ?) desc, c.id limit 1', [RegrasEdital::chaveCargo($cargo), $arquivoId, $arquivoId, $arquivoId]);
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

    /**
     * Grava (ou substitui) a estrutura de um cargo, ligada ao concurso do edital e ao cargo do concurso (cargos, origem
     * 'edital'), com os tópicos em edital_topicos (assunto reconhecido pela taxonomia). Também mantém edital_conteudos.topicos.
     * @param array{cargo:string, blocos:list<array>} $e saída de RegrasEdital::estrutura
     */
    public function gravar(string $arquivoId, array $e): void
    {
        $db = $this->db;
        $chave = RegrasEdital::chaveCargo($e['cargo']);
        $ev = $db->one('select e.id, e.concurso_id from diztudo.acervo_arquivos a join diztudo.acervo_eventos e on e.banca = a.banca and e.codigo = a.evento where a.id = ?', [$arquivoId]);
        $eventoId = $ev && $ev['id'] !== null ? (int)$ev['id'] : null;
        $concursoId = $ev && ($ev['concurso_id'] ?? null) !== null ? (int)$ev['concurso_id'] : null;
        $cargoId = null;
        $chaveCat = RegrasOrgaos::chave($e['cargo']);
        if ($eventoId !== null && $chaveCat !== '') {
            $db->execute("insert into diztudo.cargos (evento_id, nome, chave, origem) values (?, ?, ?, 'edital') on conflict (evento_id, chave) do nothing",
                [$eventoId, mb_substr($e['cargo'], 0, 300), $chaveCat]);
            $cargoId = (int)($db->one('select id from diztudo.cargos where evento_id = ? and chave = ?', [$eventoId, $chaveCat])['id'] ?? 0) ?: null;
        }
        $id = (string)($db->one("insert into diztudo.edital_cargos (arquivo_id, cargo, cargo_chave, evento_id, cargo_id, concurso_id) values (?, ?, ?, ?, ?, ?)
            on conflict (arquivo_id, cargo_chave) do update set cargo = excluded.cargo, evento_id = excluded.evento_id, cargo_id = excluded.cargo_id,
            concurso_id = excluded.concurso_id, atualizado_em = now() returning id", [$arquivoId, $e['cargo'], $chave, $eventoId, $cargoId, $concursoId])['id']);
        $db->execute('delete from diztudo.edital_blocos where cargo_id = ?', [$id]);
        $assuntos = RegrasQuestoes::assuntos();
        $usarPares = !empty($db->one("select to_regclass('diztudo.tax_chaves_publicadas')::text as tabela")['tabela'])
            && !empty($db->one("select 1 as ok from diztudo.tax_prep_cargas where arquivo like 'importacao:%'
                and resumo->>'simulacao'='false' limit 1"));
        foreach ($e['blocos'] as $i => $b) {
            $bid = (string)$db->one('insert into diztudo.edital_blocos (cargo_id, bloco, nome_original, questoes, ordem) values (?, ?, ?, ?, ?) returning id',
                [$id, $b['bloco'], $b['nome_original'], $b['questoes'], $i + 1])['id'];
            foreach ($b['conteudos'] as $j => $c) {
                $cid = (string)$db->one('insert into diztudo.edital_conteudos (bloco_id, disciplina, nome_original, questoes, topicos, ordem) values (?, ?, ?, ?, ?::jsonb, ?) returning id',
                    [$bid, $c['disciplina'], $c['nome_original'], $c['questoes'], json_encode($c['topicos'], JSON_UNESCAPED_UNICODE), $j + 1])['id'];
                if (!$c['topicos']) continue;
                $pares = [];
                if ($usarPares) {
                    $linhas = $db->query("select k.texto,k.disciplina,k.assunto from diztudo.tax_chaves_publicadas k
                        where k.rotulo=? and k.texto in (select jsonb_array_elements_text(?::jsonb))
                        order by k.texto,k.ordem", [$c['nome_original'], json_encode($c['topicos'], JSON_THROW_ON_ERROR)]);
                    foreach ($linhas as $linha) $pares[$linha['texto']][] = $linha;
                }
                $valores = [];
                $params = [];
                foreach (array_values($c['topicos']) as $k => $t) {
                    $as = $c['disciplina'] !== null && isset($assuntos[$c['disciplina']]) ? RegrasEdital::assuntoDoTopico($t, $assuntos[$c['disciplina']]) : null;
                    $valores[] = '(?, ?, ?, ?, ?)';
                    // o assunto achado pelo nome pode ser um alias (assunto de outra disciplina): grava o canônico, que é o que existe em diztudo.assuntos
                    [$dAs, $as] = $as !== null ? (RegrasQuestoes::aliases((string)$c['disciplina'])[$as] ?? [$c['disciplina'], $as]) : [null, null];
                    $principal = $pares[$t][0] ?? ['disciplina' => $dAs, 'assunto' => $as];
                    array_push($params, $cid, $k + 1, $t, $principal['disciplina'], $principal['assunto']);
                }
                $db->execute('insert into diztudo.edital_topicos (conteudo_id, ordem, texto, disciplina, assunto) values ' . implode(', ', $valores), $params);
                if (!empty($c['mapa'])) {
                    // estrutura pronta (migração 048): ligação tópico → assunto dada por quem estruturou, só com códigos ativos
                    $lig = [];
                    foreach ($c['mapa'] as $ordem => $pares2) foreach ($pares2 as [$dl, $al]) $lig[] = ['o' => (int)$ordem, 'd' => $dl, 'a' => $al];
                    $db->execute("insert into diztudo.edital_topico_assuntos (topico_id, disciplina, assunto)
                        select t.id, v.d, v.a from jsonb_to_recordset(?::jsonb) as v(o int, d text, a text)
                          join diztudo.edital_topicos t on t.conteudo_id = ? and t.ordem = v.o
                         where exists (select 1 from diztudo.disciplinas x where x.codigo = v.d)
                           and (v.a is null or exists (select 1 from diztudo.assuntos y where y.disciplina = v.d and y.codigo = v.a and y.ativo))
                        on conflict do nothing", [json_encode($lig, JSON_THROW_ON_ERROR), $cid]);
                    $db->execute("update diztudo.edital_topicos t set disciplina = l.disciplina, assunto = l.assunto
                          from (select distinct on (a.topico_id) a.topico_id, a.disciplina, a.assunto from diztudo.edital_topico_assuntos a
                                  join diztudo.edital_topicos t2 on t2.id = a.topico_id and t2.conteudo_id = ?
                                 where a.assunto is not null order by a.topico_id, a.disciplina, a.assunto) l
                         where t.conteudo_id = ? and t.id = l.topico_id and t.assunto is null", [$cid, $cid]);
                }
                if ($pares) {
                    $db->execute("insert into diztudo.edital_topico_assuntos(topico_id,disciplina,assunto)
                        select t.id,k.disciplina,k.assunto from diztudo.edital_topicos t
                        join diztudo.tax_chaves_publicadas k on k.texto=t.texto and k.rotulo=? where t.conteudo_id=?
                        on conflict do nothing", [$c['nome_original'],$cid]);
                }
            }
        }
    }

    /**
     * Editais de abertura com texto e ainda sem extração em massa (ou que falharam menos de 3 vezes, há mais de um dia),
     * os mais recentes primeiro (concursos abertos ou recém-abertos antes).
     * @return list<array{id:string, banca:string, ano:?int}>
     */
    public function pendentes(int $n): array
    {
        return array_map(fn($l) => ['id' => (string)$l['id'], 'banca' => (string)$l['banca'], 'ano' => $l['ano'] !== null ? (int)$l['ano'] : null],
            $this->db->query("select a.id, a.banca, e.ano from diztudo.acervo_arquivos a
                join diztudo.acervo_eventos e on e.banca = a.banca and e.codigo = a.evento
                left join diztudo.edital_extracoes x on x.arquivo_id = a.id
                join diztudo.fila_texto t on t.arquivo_id = a.id and t.situacao = 'extraido'
               where a.tipo = 'edital_abertura'
                 and not exists (select 1 from diztudo.edital_cargos c where c.arquivo_id = a.id)
                 and (x.arquivo_id is null or (x.situacao = 'falhou' and x.tentativas < 3 and x.em < now() - interval '1 day'))
               order by e.ano desc nulls last, a.data_arquivo desc nulls last, a.id desc limit ?", [$n]));
    }

    /**
     * Estruturas prontas (migração 048) ainda não aplicadas, de editais sem estrutura gravada.
     * @return list<array{id:string, estrutura:string, fonte:string}>
     */
    public function prontas(int $n): array
    {
        if (!$this->db->one("select to_regclass('diztudo.edital_estruturas_prontas')::text as t")['t']) return [];
        return array_map(fn($l) => ['id' => (string)$l['arquivo_id'], 'estrutura' => (string)$l['estrutura'], 'fonte' => (string)$l['fonte']],
            $this->db->query("select p.arquivo_id, p.estrutura::text as estrutura, p.fonte from diztudo.edital_estruturas_prontas p
                 where p.aplicada_em is null and p.erro is null
                 order by p.criado_em limit ?", [$n]));   // sem pular edital que já tem cargos: a aplicação interrompida no meio é retomada
    }

    /** Lotes de estruturas no armazenamento (migração 050) ainda não lidos. @return list<array{objeto:string, banca:string, deposito:int, sha256:string, fonte:string}> */
    public function lotesPendentes(int $n): array
    {
        if (!$this->db->one("select to_regclass('diztudo.edital_estruturas_lotes')::text as t")['t']) return [];
        return array_map(fn($l) => ['objeto' => (string)$l['objeto'], 'banca' => (string)$l['banca'], 'deposito' => (int)$l['deposito'],
                'sha256' => (string)$l['sha256'], 'fonte' => (string)$l['fonte']],
            $this->db->query('select objeto, banca, deposito, sha256, fonte from diztudo.edital_estruturas_lotes where aplicado_em is null and erro is null order by criado_em limit ?', [$n]));
    }

    public function marcarLote(string $objeto, ?string $erro, int $editais = 0): void
    {
        $this->db->execute('update diztudo.edital_estruturas_lotes set aplicado_em = case when ?::text is null then now() end, erro = ?, editais = ? where objeto = ?',
            [$erro, $erro !== null ? mb_substr($erro, 0, 500) : null, $editais, $objeto]);
    }

    /** Grava (ou troca) a estrutura pronta de um edital; só se o arquivo existir no acervo. Devolve se gravou. */
    public function gravarPronta(string $arquivoId, string $estruturaJson, string $fonte): bool
    {
        return (bool)$this->db->one("insert into diztudo.edital_estruturas_prontas (arquivo_id, estrutura, fonte)
            select a.id, ?::jsonb, ? from diztudo.acervo_arquivos a where a.id = ?
            on conflict (arquivo_id) do update set estrutura = excluded.estrutura, fonte = excluded.fonte, criado_em = now(), aplicada_em = null, erro = null
            returning arquivo_id", [$estruturaJson, $fonte, $arquivoId]);
    }

    public function marcarPronta(string $arquivoId, ?string $erro): void
    {
        $this->db->execute('update diztudo.edital_estruturas_prontas set aplicada_em = case when ?::text is null then now() end, erro = ? where arquivo_id = ?',
            [$erro, $erro !== null ? mb_substr($erro, 0, 500) : null, $arquivoId]);
    }

    public function registrar(string $arquivoId, string $situacao, ?int $cargos, ?string $dataProva, ?string $erro): void
    {
        $this->db->execute("insert into diztudo.edital_extracoes (arquivo_id, situacao, cargos, data_prova, erro) values (?, ?, ?, ?::date, ?)
            on conflict (arquivo_id) do update set situacao = excluded.situacao, cargos = excluded.cargos, data_prova = excluded.data_prova,
            erro = excluded.erro, tentativas = diztudo.edital_extracoes.tentativas + 1, em = now()",
            [$arquivoId, $situacao, $cargos, $dataProva, $erro !== null ? mb_substr($erro, 0, 500) : null]);
        // data da prova no concurso (migração 025), se ele ainda não tiver
        if ($dataProva !== null) {
            $this->db->execute('update diztudo.concursos k set data_prova = ?::date from diztudo.acervo_arquivos a
                join diztudo.acervo_eventos e on e.banca = a.banca and e.codigo = a.evento
                where a.id = ? and k.id = e.concurso_id and k.data_prova is null', [$dataProva, $arquivoId]);
        }
    }

    /** Editais tentados hoje (limite diário da extração em massa). */
    public function tentadosHoje(): int
    {
        return (int)($this->db->one('select count(*) as n from diztudo.edital_extracoes where em >= current_date')['n'] ?? 0);
    }

    /** @return array<string,int> situação => editais */
    public function resumo(): array
    {
        $r = [];
        foreach ($this->db->query('select situacao, count(*) as n from diztudo.edital_extracoes group by situacao') as $l) $r[(string)$l['situacao']] = (int)$l['n'];
        return $r;
    }

    /**
     * Editais de abertura e retificações (inclui as mudanças de data) com texto e ainda sem leitura da data da prova
     * (migração 046), dos concursos mais recentes para os mais antigos. As leituras que falharam voltam depois de um dia.
     * @return list<array{id:string, ano:?int}>
     */
    public function pendentesData(int $n): array
    {
        return array_map(fn($l) => ['id' => (string)$l['id'], 'ano' => $l['ano'] !== null ? (int)$l['ano'] : null],
            $this->db->query("select a.id, e.ano from diztudo.acervo_arquivos a
                join diztudo.acervo_eventos e on e.banca = a.banca and e.codigo = a.evento
                join diztudo.fila_texto t on t.arquivo_id = a.id and t.situacao = 'extraido'
                left join diztudo.edital_datas x on x.arquivo_id = a.id
               where a.tipo in ('edital_abertura', 'edital_retificacao') and e.concurso_id is not null
                 and (x.arquivo_id is null or (x.erro is not null and x.lido_em < now() - interval '1 day'))
               order by e.ano desc nulls last, a.data_arquivo desc nulls last, a.id desc limit ?", [$n]));
    }

    /**
     * Grava a data lida no edital e atualiza a do concurso: vale a do documento publicado por último (data do arquivo,
     * depois o id) entre os que trazem data, para a retificação ou remarcação prevalecer sobre o edital de abertura.
     */
    public function registrarData(string $arquivoId, ?string $dataProva, ?string $erro = null): void
    {
        $this->db->execute('insert into diztudo.edital_datas (arquivo_id, data_prova, erro) values (?, ?::date, ?)
            on conflict (arquivo_id) do update set data_prova = excluded.data_prova, erro = excluded.erro, lido_em = now()',
            [$arquivoId, $dataProva, $erro !== null ? mb_substr($erro, 0, 500) : null]);
        if ($dataProva === null) return;
        $this->db->execute('update diztudo.concursos k set data_prova = (
                select x.data_prova from diztudo.edital_datas x
                  join diztudo.acervo_arquivos a2 on a2.id = x.arquivo_id
                  join diztudo.acervo_eventos e2 on e2.banca = a2.banca and e2.codigo = a2.evento
                 where e2.concurso_id = k.id and x.data_prova is not null
                 order by a2.data_arquivo desc nulls last, a2.id desc limit 1)
              from diztudo.acervo_arquivos a join diztudo.acervo_eventos e on e.banca = a.banca and e.codigo = a.evento
             where a.id = ? and k.id = e.concurso_id', [$arquivoId]);
    }
}
