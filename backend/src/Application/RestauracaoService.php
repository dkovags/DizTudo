<?php
declare(strict_types=1);

namespace DizTudo\Application;

use DizTudo\Infra\Db\Database;
use DizTudo\Infra\Db\Migracao;

/**
 * Restauração do banco central numa base nova a partir da exportação diária no Google Drive (09/12/2026: o projeto antigo
 * foi suspenso por cota de transferência). Só age numa base preparada para isso: a tabela public.restauracao, criada à mão
 * no projeto novo, guarda a pasta de origem, a fase e o progresso de cada tabela; sem ela, não faz nada. Retoma de onde
 * parou a cada execução, dentro do tempo dado.
 *   esquema → tabelas, funções, visões e índices (migrations/restauracao/central_esquema.sql), num lote só
 *   dados   → cada .csv.gz da pasta, em lotes, com os tipos do _colunas.json (vazio vira null quando a coluna aceita null)
 *   final   → chaves estrangeiras, sequências no maior id e visões materializadas atualizadas
 * A tabela de armazenamentos vem cifrada e fica de fora: o registro é refeito à parte.
 */
final class RestauracaoService
{
    private const LOTE_LINHAS = 400;
    private const LOTE_BYTES = 700_000;

    /** @param object $drive com baixar(caminho) e listarSemCriar(pasta) */
    public function __construct(private readonly Database $db, private readonly object $drive, private readonly string $pastaMigracoes)
    {
    }

    /** A base atual está preparada para restauração e ainda não terminou? */
    public function pendente(): bool
    {
        try {
            $l = $this->db->one("select fase from public.restauracao where tabela = '_controle'");
        } catch (\Throwable) {
            return false;
        }
        return $l !== null && $l['fase'] !== 'concluida';
    }

    /** @return array{fase:string, tabelas:int, linhas:int, erros:list<string>} */
    public function executar(int $segundos, callable $log): array
    {
        $fim = time() + $segundos;
        $ctl = $this->db->one("select fase, origem from public.restauracao where tabela = '_controle'");
        if (!$ctl) throw new \RuntimeException('base não preparada para restauração (falta public.restauracao)');
        $r = ['fase' => (string)$ctl['fase'], 'tabelas' => 0, 'linhas' => 0, 'erros' => []];
        $origem = trim((string)$ctl['origem'], '/');
        if ($r['fase'] === 'esquema') {
            $cmds = Migracao::comandos((string)file_get_contents($this->pastaMigracoes . '/central_esquema.sql'));
            $this->db->transaction(function () use ($cmds) {
                $this->db->execute('set local check_function_bodies = false');
                foreach ($cmds as $c) if (trim($c) !== '') $this->db->execute($c);
            });
            $this->fase('dados');
            $r['fase'] = 'dados';
            $log('restauração: esquema aplicado (' . count($cmds) . ' comandos)');
        }
        if ($r['fase'] === 'dados') {
            $colunas = json_decode($this->drive->baixar("$origem/_colunas.json"), true, 512, JSON_THROW_ON_ERROR);
            $arquivos = array_values(array_filter($this->drive->listarSemCriar($origem), fn($n) => str_ends_with($n, '.csv.gz')));
            sort($arquivos);
            $feitas = [];
            foreach ($this->db->query("select tabela, linhas, concluida from public.restauracao where tabela <> '_controle'") as $l) $feitas[$l['tabela']] = $l;
            foreach ($arquivos as $arq) {
                $tabela = substr($arq, 0, -7);
                if (in_array($feitas[$tabela]['concluida'] ?? 'f', [true, 't', 'true'], true)) continue;
                if (time() >= $fim) return $r;
                if (!isset($colunas[$tabela])) { $r['erros'][] = "$tabela: sem colunas no _colunas.json"; continue; }
                try {
                    $n = $this->carregar($origem, $arq, $tabela, $colunas[$tabela], (int)($feitas[$tabela]['linhas'] ?? 0), $fim, $log);
                    $r['linhas'] += $n['linhas'];
                    if ($n['completa']) $r['tabelas']++;
                    else return $r;
                } catch (\Throwable $e) {
                    $msg = mb_substr($e->getMessage(), 0, 500);
                    $this->db->execute("insert into public.restauracao (tabela, erro) values (?, ?) on conflict (tabela) do update set erro = excluded.erro, atualizado_em = now()", [$tabela, $msg]);
                    $r['erros'][] = "$tabela: $msg";
                    $log("restauração: $tabela: $msg");
                    return $r;   // não segue com tabela pela metade: a próxima execução tenta de novo
                }
            }
            $this->fase('final');
            $r['fase'] = 'final';
        }
        if ($r['fase'] === 'final') {
            foreach (Migracao::comandos((string)file_get_contents($this->pastaMigracoes . '/central_chaves.sql')) as $c) {
                if (trim($c) === '') continue;
                try {
                    $this->db->execute($c);
                } catch (\Throwable $e) {
                    // dado órfão herdado do banco antigo: a chave entra sem conferir o passado (NOT VALID) e o caso fica registrado
                    try { $this->db->execute(preg_replace('/;?\s*$/', '', $c) . ' NOT VALID'); } catch (\Throwable) {}
                    $r['erros'][] = 'chave: ' . mb_substr($e->getMessage(), 0, 300);
                }
            }
            foreach ($this->db->query("select s.relname as seq, t.relname as tabela, a.attname as coluna
                    from pg_class s join pg_depend d on d.objid = s.oid and d.deptype in ('a', 'i') join pg_class t on t.oid = d.refobjid
                    join pg_attribute a on a.attrelid = t.oid and a.attnum = d.refobjsubid join pg_namespace n on n.oid = s.relnamespace
                    where s.relkind = 'S' and n.nspname = 'diztudo'") as $s) {
                $this->db->execute(sprintf('select setval(%s, greatest(coalesce((select max("%s") from diztudo."%s"), 0), 1), (select count(*) > 0 from diztudo."%s"))',
                    "'diztudo.\"" . $s['seq'] . "\"'", $s['coluna'], $s['tabela'], $s['tabela']));
            }
            foreach ($this->db->query("select matviewname from pg_matviews where schemaname = 'diztudo' order by matviewname") as $m) {
                try { $this->db->execute('refresh materialized view diztudo."' . $m['matviewname'] . '"'); }
                catch (\Throwable $e) { $r['erros'][] = 'visão ' . $m['matviewname'] . ': ' . mb_substr($e->getMessage(), 0, 200); }
            }
            $this->db->execute("update public.restauracao set erro = ? where tabela = '_controle'", [$r['erros'] ? implode(' | ', $r['erros']) : null]);
            $this->fase('concluida');
            $r['fase'] = 'concluida';
            $log('restauração concluída' . ($r['erros'] ? ' com avisos: ' . implode(' | ', $r['erros']) : ''));
        }
        return $r;
    }

    /** @return array{linhas:int, completa:bool} */
    private function carregar(string $origem, string $arq, string $tabela, array $cols, int $pular, int $fim, callable $log): array
    {
        $csv = gzdecode($this->drive->baixar("$origem/$arq"));
        if ($csv === false) throw new \RuntimeException('arquivo .gz ilegível');
        $tipos = [];
        foreach ($cols as $c) $tipos[$c['column_name']] = ['tipo' => (string)$c['data_type'], 'nulo' => ($c['is_nullable'] ?? 'YES') === 'YES'];
        $f = fopen('php://temp', 'w+');
        fwrite($f, $csv);
        unset($csv);
        rewind($f);
        $cab = fgetcsv($f, null, ',', '"', '');
        if (!$cab) { fclose($f); $this->marcar($tabela, 0, true); return ['linhas' => 0, 'completa' => true]; }
        $lista = implode(', ', array_map(fn($c) => '"' . str_replace('"', '""', $c) . '"', $cab));
        // a exportação paginava por "order by 1" (09/12/2026): com escrita no banco durante a cópia, linhas podiam se repetir
        // entre páginas; a repetida fica de fora
        $sql = "insert into diztudo.\"$tabela\" ($lista) select $lista from jsonb_populate_recordset(null::diztudo.\"$tabela\", ?::jsonb) on conflict do nothing";
        $i = 0; $lote = []; $bytes = 0; $carregadas = 0;
        while (($l = fgetcsv($f, null, ',', '"', '')) !== false) {
            if ($l === [null]) continue;
            if ($i++ < $pular) continue;
            $o = [];
            foreach ($cab as $k => $c) $o[$c] = self::valor($l[$k] ?? null, $tipos[$c] ?? ['tipo' => 'text', 'nulo' => true]);
            $lote[] = $o;
            $bytes += strlen(implode('', array_map('strval', $l)));
            if (count($lote) >= self::LOTE_LINHAS || $bytes >= self::LOTE_BYTES) {
                $this->db->execute($sql, [json_encode($lote, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
                $carregadas += count($lote);
                $this->marcar($tabela, $pular + $carregadas, false);
                $lote = []; $bytes = 0;
                if (time() >= $fim) { fclose($f); return ['linhas' => $carregadas, 'completa' => false]; }
            }
        }
        fclose($f);
        if ($lote) { $this->db->execute($sql, [json_encode($lote, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]); $carregadas += count($lote); }
        $this->marcar($tabela, $pular + $carregadas, true);
        $log("restauração: $tabela com " . ($pular + $carregadas) . ' linhas');
        return ['linhas' => $carregadas, 'completa' => true];
    }

    /**
     * Completa uma tabela com linhas de outra exportação, só as que passarem no filtro (SQL sobre o alias r, a linha
     * vinda do arquivo) e que ainda não existam. Para buracos deixados pela exportação de origem. @return int linhas lidas
     */
    public function complementar(string $pasta, string $tabela, string $filtro): int
    {
        $pasta = trim($pasta, '/');
        $colunas = json_decode($this->drive->baixar("$pasta/_colunas.json"), true, 512, JSON_THROW_ON_ERROR)[$tabela] ?? null;
        if (!$colunas) throw new \RuntimeException("$tabela fora do _colunas.json de $pasta");
        $csv = gzdecode($this->drive->baixar("$pasta/$tabela.csv.gz"));
        if ($csv === false) throw new \RuntimeException('arquivo .gz ilegível');
        $tipos = [];
        foreach ($colunas as $c) $tipos[$c['column_name']] = ['tipo' => (string)$c['data_type'], 'nulo' => ($c['is_nullable'] ?? 'YES') === 'YES'];
        $f = fopen('php://temp', 'w+'); fwrite($f, $csv); unset($csv); rewind($f);
        $cab = fgetcsv($f, null, ',', '"', '');
        $lista = implode(', ', array_map(fn($c) => '"' . str_replace('"', '""', $c) . '"', $cab));
        $sel = implode(', ', array_map(fn($c) => 'r."' . str_replace('"', '""', $c) . '"', $cab));
        $sql = "insert into diztudo.\"$tabela\" ($lista) select $sel from jsonb_populate_recordset(null::diztudo.\"$tabela\", ?::jsonb) r where $filtro on conflict do nothing";
        $lote = []; $n = 0;
        while (($l = fgetcsv($f, null, ',', '"', '')) !== false) {
            if ($l === [null]) continue;
            $o = [];
            foreach ($cab as $k => $c) $o[$c] = self::valor($l[$k] ?? null, $tipos[$c] ?? ['tipo' => 'text', 'nulo' => true]);
            $lote[] = $o; $n++;
            if (count($lote) >= self::LOTE_LINHAS) { $this->db->execute($sql, [json_encode($lote, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]); $lote = []; }
        }
        fclose($f);
        if ($lote) $this->db->execute($sql, [json_encode($lote, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
        return $n;
    }

    /** Texto do CSV para o valor JSON da coluna: vazio é null (se a coluna aceitar), json/jsonb volta a ser objeto. */
    public static function valor(?string $v, array $t): mixed
    {
        if ($v === null || ($v === '' && $t['nulo'])) return null;
        if ($t['tipo'] === 'jsonb' || $t['tipo'] === 'json') {
            if ($v === '') return null;
            try { return json_decode($v, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING); } catch (\JsonException) { return $v; }
        }
        if ($t['tipo'] === 'boolean') return in_array($v, ['t', 'true', '1'], true) ? true : (in_array($v, ['f', 'false', '0', ''], true) ? false : $v);
        return $v;
    }

    private function marcar(string $tabela, int $linhas, bool $concluida): void
    {
        $this->db->execute('insert into public.restauracao (tabela, linhas, concluida, erro) values (?, ?, ?, null)
            on conflict (tabela) do update set linhas = excluded.linhas, concluida = excluded.concluida, erro = null, atualizado_em = now()',
            [$tabela, $linhas, $concluida]);
    }

    private function fase(string $fase): void
    {
        $this->db->execute("update public.restauracao set fase = ?, atualizado_em = now() where tabela = '_controle'", [$fase]);
    }
}
