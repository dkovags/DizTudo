<?php
declare(strict_types=1);

namespace DizTudo\Repository;

use DizTudo\Infra\Db\Database;
use DizTudo\Infra\Db\Json;

/**
 * Expurgo de questões (migração 045, no banco central): registros inconsistentes encontrados no tratamento das questões
 * (quarentena da carga, diferenças da recarga, cadernos que não separaram, classificações duvidosas), guardados com os
 * dados úteis para tratamento posterior. Registrar de novo o mesmo caso (etapa, motivo, caderno e número) só atualiza
 * o detalhe; a situação (pendente, tratado, descartado) fica como estava, a não ser que a linha nova traga outra.
 */
final class ExpurgoQuestoesRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @param list<array{etapa:string, motivo:string, banca:string, arquivo_id:int|string, evento?:?string, concurso_id?:int|string|null,
     *   numero?:?int, hash?:?string, base?:?string, detalhe?:array, situacao?:string}> $linhas
     */
    public function registrar(array $linhas): void
    {
        if (!$this->existe()) return;
        foreach (array_chunk($linhas, 500) as $parte) {
            $json = Json::codificar(array_map(fn($l) => [
                'etapa' => $l['etapa'], 'motivo' => $l['motivo'], 'banca' => $l['banca'], 'evento' => $l['evento'] ?? null,
                'concurso_id' => isset($l['concurso_id']) ? (int)$l['concurso_id'] : null, 'arquivo_id' => (int)$l['arquivo_id'],
                'numero' => isset($l['numero']) ? (int)$l['numero'] : null, 'hash' => $l['hash'] ?? null, 'base' => $l['base'] ?? null,
                'detalhe' => (object)($l['detalhe'] ?? []), 'situacao' => $l['situacao'] ?? null,
            ], $parte));
            $this->db->execute("insert into diztudo.questoes_expurgo (etapa, motivo, banca, evento, concurso_id, arquivo_id, numero, hash, base, detalhe, situacao, tratado_em)
                select x.etapa, x.motivo, x.banca, x.evento, x.concurso_id, x.arquivo_id, x.numero, x.hash, x.base, x.detalhe,
                       coalesce(x.situacao, 'pendente'), case when x.situacao = 'tratado' then now() end
                  from jsonb_to_recordset(?::jsonb) as x(etapa text, motivo text, banca text, evento text, concurso_id bigint, arquivo_id bigint,
                       numero smallint, hash text, base text, detalhe jsonb, situacao text)
                 where exists (select 1 from diztudo.acervo_arquivos a where a.id = x.arquivo_id)
                on conflict (etapa, motivo, arquivo_id, (coalesce(numero, -1))) do update
                   set detalhe = excluded.detalhe, hash = excluded.hash, base = coalesce(excluded.base, diztudo.questoes_expurgo.base),
                       situacao = case when excluded.situacao <> 'pendente' then excluded.situacao else diztudo.questoes_expurgo.situacao end,
                       atualizado_em = now()", [$json]);
        }
    }

    /**
     * Mantém em dia o expurgo da separação: os cadernos que passaram a separar ficam como tratados e os que estão em
     * revisar ou sem_questoes entram (ou têm os problemas atualizados).
     */
    public function atualizarSeparacao(): void
    {
        if (!$this->existe()) return;
        $this->db->execute("update diztudo.questoes_expurgo x set situacao = 'tratado', tratado_em = now(), atualizado_em = now()
             from diztudo.fila_questoes q
            where x.etapa = 'separacao' and x.situacao = 'pendente' and q.arquivo_id = x.arquivo_id
              and q.situacao in ('separado', 'carregado', 'classificado')");
        // triagem: pacote já desmembrado (as partes seguem na fila) e documento que não é prova objetiva (oral, discursiva,
        // edital, capa) entram como descartados; o resto fica pendente, com a categoria em detalhe->triagem
        $this->db->execute("insert into diztudo.questoes_expurgo (etapa, motivo, banca, evento, concurso_id, arquivo_id, detalhe, situacao, observacao)
             select 'separacao', q.situacao, a.banca, a.evento, e.concurso_id, a.id,
                    jsonb_build_object('problemas', coalesce(to_jsonb(q.problemas), '[]'::jsonb), 'questoes', q.questoes, 'formato', q.formato,
                                       'descricao', a.descricao, 'nome_arquivo', a.nome_arquivo, 'paginas', a.paginas, 'triagem', t.cat),
                    case when t.cat in ('pacote_desmembrado', 'nao_e_prova_objetiva') then 'descartado' else 'pendente' end,
                    case t.cat when 'pacote_desmembrado' then 'pacote ZIP desmembrado: as partes seguem na fila'
                               when 'nao_e_prova_objetiva' then 'documento que não é prova objetiva (tipo errado no acervo)' end
               from diztudo.fila_questoes q
               join diztudo.acervo_arquivos a on a.id = q.arquivo_id
               left join diztudo.acervo_eventos e on e.banca = a.banca and e.codigo = a.evento
               cross join lateral (select case
                    when q.situacao = 'revisar' and exists (select 1 from diztudo.acervo_arquivos p where p.pacote_id = a.id) then 'pacote_desmembrado'
                    when coalesce(a.descricao, '') || ' ' || coalesce(a.nome_arquivo, '') ~* ?
                      then 'nao_e_prova_objetiva'
                    when q.situacao = 'sem_questoes' then 'prova_sem_questoes_separadas'
                    else 'prova_com_defeitos' end as cat) t
              where q.situacao in ('revisar', 'sem_questoes')
             on conflict (etapa, motivo, arquivo_id, (coalesce(numero, -1))) do update
                set detalhe = diztudo.questoes_expurgo.detalhe || excluded.detalhe,
                    situacao = case when diztudo.questoes_expurgo.situacao = 'tratado' then excluded.situacao else diztudo.questoes_expurgo.situacao end,
                    observacao = coalesce(diztudo.questoes_expurgo.observacao, excluded.observacao),
                    tratado_em = case when diztudo.questoes_expurgo.situacao = 'tratado' then null else diztudo.questoes_expurgo.tratado_em end,
                    atualizado_em = now()
              where diztudo.questoes_expurgo.detalhe is distinct from diztudo.questoes_expurgo.detalhe || excluded.detalhe
                 or diztudo.questoes_expurgo.situacao = 'tratado'", [self::NAO_OBJETIVA]);
    }

    /** Descrição ou nome de arquivo de documento que não é prova objetiva, mesmo com o tipo prova_objetiva no acervo. */
    public const NAO_OBJETIVA = '(prova oral|oral -|discursiv|prova escrita|reda[çc][ãa]o|padr[õo]es de resposta|padr[ãa]o de resposta|pe[çc]a pr[áa]tica|edital|capa d|envelope|resultado|convoca|comunicado|retifica|suspens|altera[çc][ãa]o da data|aviso|cronograma|t[íi]tulos|prova pr[áa]tica|teste f[íi]sico|taf\\M)';

    private ?bool $existe = null;

    private function existe(): bool
    {
        return $this->existe ??= (bool)$this->db->one("select to_regclass('diztudo.questoes_expurgo')::text as t")['t'];
    }
}
