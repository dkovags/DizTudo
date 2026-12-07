<?php
declare(strict_types=1);

namespace DizTudo\Repository;

use DizTudo\Infra\Db\Database;

/**
 * Preparação da taxonomia (migração 036): carga das sementes do repositório (backend/sementes/taxonomia_*.json.gz,
 * exportadas da planilha mestre) nas tabelas tax_prep_*. Cada semente é carregada uma vez só, e a carga nunca
 * sobrescreve o que já existe (a revisão feita no banco prevalece). Depois da carga, as ocorrências são recalculadas
 * dos editais extraídos, e pares de editais novos entram como 'novo'.
 */
final class TaxonomiaPreparacaoRepository
{
    private const LOTE = 400;

    public function __construct(private readonly Database $db)
    {
    }

    /** Carrega as sementes ainda não carregadas. @return list<array<string, mixed>> resumo de cada carga feita */
    public function carregarSementes(string $pasta, callable $log): array
    {
        if ($this->db->one("select to_regclass('diztudo.tax_prep_cargas') as t")['t'] === null) return [];   // migração 036 ainda não aplicada
        $feitas = [];
        foreach (glob(rtrim($pasta, '/') . '/taxonomia_*.json.gz') ?: [] as $arq) {
            $nome = basename($arq);
            if ($this->db->one('select 1 as x from diztudo.tax_prep_cargas where arquivo = ?', [$nome]) !== null) continue;
            $dados = json_decode((string)gzdecode((string)file_get_contents($arq)), true);
            if (!is_array($dados) || !isset($dados['pares'])) { $log("taxonomia: semente $nome ilegível"); continue; }
            $r = $this->carregar($dados);
            $occ = $this->db->one('select * from diztudo.tax_prep_atualizar_ocorrencias()');
            $r += ['pares_novos_dos_editais' => (int)($occ['novos'] ?? 0), 'ocorrencias_atualizadas' => (int)($occ['atualizados'] ?? 0)];
            $this->db->execute('insert into diztudo.tax_prep_cargas (arquivo, resumo) values (?, ?::jsonb)', [$nome, json_encode($r, JSON_UNESCAPED_UNICODE)]);
            $log("taxonomia: semente $nome carregada " . json_encode($r, JSON_UNESCAPED_UNICODE));
            $feitas[] = ['arquivo' => $nome] + $r;
        }
        if (!$feitas && $this->db->one("select 1 as ok from diztudo.tax_prep_cargas
            where arquivo like 'importacao:%' and resumo->>'simulacao'='false' limit 1")) {
            $occ = $this->db->one('select * from diztudo.tax_prep_atualizar_ocorrencias()');
            if ((int)$occ['novos'] > 0) $log('taxonomia: ' . $occ['novos'] . ' pares novos para revisão');
        }
        return $feitas;
    }

    /** @param array{disciplinas?:list<array>, catalogo?:list<array>, pares:list<array>} $dados @return array<string, int> */
    public function carregar(array $dados): array
    {
        $r = ['disciplinas' => 0, 'catalogo' => 0, 'pares' => 0];
        foreach (array_chunk($dados['disciplinas'] ?? [], self::LOTE) as $lote) {
            $r['disciplinas'] += $this->contar("insert into diztudo.tax_prep_disciplinas (codigo, nome, area, uso, origem)
                select codigo, nome, area, uso, origem from jsonb_to_recordset(?::jsonb) as x(codigo text, nome text, area text, uso text, origem text)
                on conflict (codigo) do nothing returning 1", $lote);
        }
        foreach (array_chunk($dados['catalogo'] ?? [], self::LOTE) as $lote) {
            $r['catalogo'] += $this->contar("insert into diztudo.tax_prep_catalogo (disciplina, codigo, nome, pai, nivel, papel, elegivel, origem, observacao)
                select disciplina, codigo, nome, pai, nivel, papel, elegivel, origem, observacao
                  from jsonb_to_recordset(?::jsonb) as x(disciplina text, codigo text, nome text, pai text, nivel smallint, papel text,
                       elegivel boolean, origem text, observacao text)
                on conflict (disciplina, codigo) do nothing returning 1", $lote);
        }
        foreach (array_chunk($dados['pares'], self::LOTE) as $lote) {
            $r['pares'] += $this->contar("insert into diztudo.tax_prep_pares (rotulo, texto, origem, fonte, parecer, chaves, conceitos, justificativa,
                    situacao, etapa, revisor, revisado_em)
                select rotulo, texto, origem, fonte, parecer, coalesce(chaves, '{}'), conceitos, justificativa, coalesce(situacao, 'pendente'), etapa, revisor,
                       case when revisor is not null then now() end
                  from jsonb_to_recordset(?::jsonb) as x(rotulo text, texto text, origem text, fonte text, parecer text, chaves text[], conceitos text,
                       justificativa text, situacao text, etapa smallint, revisor text)
                on conflict (rotulo, texto) do nothing returning 1", $lote);
        }
        return $r;
    }

    private function contar(string $sql, array $lote): int
    {
        return count($this->db->query($sql, [json_encode($lote, JSON_UNESCAPED_UNICODE)]));
    }
}
