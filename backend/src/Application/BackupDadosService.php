<?php
declare(strict_types=1);

namespace DizTudo\Application;

use DizTudo\Infra\Backup\ClienteGoogleDrive;
use DizTudo\Infra\Db\Database;

/**
 * Backups no Google Drive além dos PDFs (aprovados pelo Diego em 06/12/2026), disparados pela tarefa de manutenção:
 *   Banco (central e bases de questões, tabela por tabela em .csv.gz, mais as colunas de cada tabela): exportação completa
 *   só às segundas, a partir das 2h → Backups/Banco/Semanais/<data> (guarda 8), e no dia 1 → Backups/Banco/Mensais/<mês>
 *   (guarda 12); quando os dois caem no mesmo dia, uma leitura só vale para as duas pastas. Nos outros dias, o snapshot
 *   diário do Neon (SnapshotNeon), que não conta como transferência.
 *   Cada exportação lê o banco inteiro e conta na cota de transferência da Neon (5 GB por projeto por mês no plano gratuito):
 *   as quatro cópias de 6 em 6 horas e as exportações separadas da semanal e da mensal estouraram a cota da central em
 *   09/12/2026 e foram retiradas.
 *   Fontes: git bundle do repositório (todas as branches e o histórico), 3h, só quando mudou → Backups/Codigo/<data>.bundle
 *     (guarda 7 diárias, 8 semanais de segunda e 12 mensais do dia 1)
 *   config.php: cifrado com a chave pública (sodium sealed box), no dia 1 ou quando mudar → Backups/Config/<data>.php.cifrado (guarda 12)
 *   Diferencial diário (pedido pelo Diego em 09/12/2026), nos dias sem exportação completa, a partir das 2h →
 *   Backups/Banco/Diferenciais/<data> (guarda 7): cada tabela é dividida em blocos (faixas de 1000 da chave primária
 *   inteira, ou 1000 linhas por resíduo do hash da chave, ou a tabela inteira sem chave) e o banco devolve só o MD5 de
 *   cada bloco. A exportação completa grava esses MD5 em <base>/_blocos.json; o diferencial compara com eles e exporta só
 *   as linhas dos blocos que mudaram (em relação à última completa, não ao dia anterior: uma completa mais o diferencial
 *   mais recente bastam). _diferencial.json lista, por tabela, os blocos trocados e os removidos.
 *   Para restaurar: carregar a completa; em cada tabela do diferencial, apagar as linhas dos blocos "trocados" e
 *   "removidos" (mesma expressão de bloco) e inserir o .csv.gz do diferencial; tabelas em "removidas" saem.
 *   O custo de transferência é só o dos MD5 (algumas centenas de linhas por tabela) e o das linhas que mudaram.
 * Os textos dos arquivos (acervo_arquivos.texto/texto_gz) ficam de fora: estão no armazenamento e vão para o Drive à parte.
 */
final class BackupDadosService
{
    private const LOTE = 1000;   // o neon_http limita o tamanho da resposta; 1000 linhas de acervo_arquivos ficam bem abaixo
    private const SEM_COLUNAS = ['acervo_arquivos' => ['texto', 'texto_gz']];
    private const BLOCO = 1000;  // linhas (ou valores da chave) por bloco do diferencial

    /**
     * @param ClienteGoogleDrive|object $drive destino com enviar(caminho, corpo), listar(pasta) e lixeira(caminho)
     * @param array<string, Database> $bases id => conexão (o central entra como 'central')
     */
    public function __construct(private readonly object $drive, private readonly array $bases, private readonly string $raiz = 'DizTudo')
    {
    }

    /**
     * O que está na hora de fazer, pela marca (arquivo JSON com a última data de cada tarefa).
     * @return list<string> tarefas: banco (segunda ou dia 1), diferencial (nos outros dias), codigo, config
     */
    public static function devidas(array $marca, \DateTimeImmutable $agora): array
    {
        $hoje = $agora->format('Y-m-d');
        $hora = (int)$agora->format('G');
        $r = [];
        $completa = $agora->format('N') === '1' || $agora->format('j') === '1';
        if ($completa && $hora >= 2 && ($marca['banco'] ?? '') !== $hoje) $r[] = 'banco';
        if (!$completa && $hora >= 2 && ($marca['diferencial'] ?? '') !== $hoje) $r[] = 'diferencial';
        if ($hora >= 3 && ($marca['codigo'] ?? '') !== $hoje) $r[] = 'codigo';
        if ($hora >= 3 && ($marca['config'] ?? '') !== $hoje) $r[] = 'config';
        return $r;
    }

    /**
     * Pastas que recebem a exportação do dia: a semanal (segunda) e a mensal (dia 1).
     * @return array<string, array{pasta:string, reter:string, guarda:int}>
     */
    public static function destinosDoDia(\DateTimeImmutable $agora): array
    {
        $hoje = $agora->format('Y-m-d');
        $r = [];
        if ($agora->format('N') === '1') $r['semanal'] = ['pasta' => "Backups/Banco/Semanais/$hoje", 'reter' => 'Backups/Banco/Semanais', 'guarda' => 8];
        if ($agora->format('j') === '1') $r['mensal'] = ['pasta' => 'Backups/Banco/Mensais/' . $agora->format('Y-m'), 'reter' => 'Backups/Banco/Mensais', 'guarda' => 12];
        return $r;
    }

    /** Tabelas com credenciais: vão cifradas com a chave pública do backup (sem a chave, ficam de fora). */
    private const CIFRADAS = ['acervo_armazenamentos'];

    /**
     * Exporta todas as bases para a pasta (substituindo o que houver nela). Um erro numa tabela não para as outras.
     * Com mais de uma pasta, o banco é lido uma vez só e cada arquivo vai para todas.
     * @param string|list<string> $pasta
     * @return array{tabelas:int, linhas:int, bytes:int, erros:array<string,string>}
     */
    public function exportarBanco(string|array $pasta, string $chavePublicaB64 = ''): array
    {
        $pastas = array_values((array)$pasta);
        $r = ['tabelas' => 0, 'linhas' => 0, 'bytes' => 0, 'erros' => [], 'puladas' => []];
        foreach ($this->bases as $id => $db) {
            $colunas = [];
            $blocos = [];
            foreach ($db->query("select c.relname as tabela from pg_class c join pg_namespace n on n.oid = c.relnamespace
                    where n.nspname = 'diztudo' and c.relkind = 'r' order by c.relname") as $t) {
                $tabela = (string)$t['tabela'];
                $cols = $db->query("select column_name, data_type, is_nullable from information_schema.columns
                    where table_schema = 'diztudo' and table_name = ? order by ordinal_position", [$tabela]);
                $colunas[$tabela] = $cols;
                $usar = array_values(array_filter(array_column($cols, 'column_name'), fn($c) => !in_array($c, self::SEM_COLUNAS[$tabela] ?? [], true)));
                // sem colunas visíveis: o papel do servidor não lê a tabela (ex.: estado, legada, lida só por função): fica de fora
                if (!$usar) { $r['puladas'][] = "$id.$tabela"; continue; }
                try {
                    $cifrar = in_array($tabela, self::CIFRADAS, true);
                    if ($cifrar && $chavePublicaB64 === '') { $r['erros']["$id.$tabela"] = 'sem chave pública: tabela com credenciais fica de fora'; continue; }
                    // MD5 dos blocos antes da leitura: o que mudar durante a exportação aparece no diferencial seguinte
                    try { $blocos[$tabela] = $this->blocos($db, $tabela, $usar); } catch (\Throwable $e) { $r['erros']["$id.$tabela (blocos)"] = mb_substr($e->getMessage(), 0, 300); }
                    [$csv, $linhas] = $this->csv($db, $tabela, $usar);
                    $gz = (string)gzencode($csv, 6);
                    unset($csv);
                    if ($cifrar) $gz = sodium_crypto_box_seal($gz, (string)base64_decode($chavePublicaB64, true));
                    foreach ($pastas as $pasta) {
                        $this->drive->enviar("{$this->raiz}/$pasta/$id/$tabela.csv.gz" . ($cifrar ? '.cifrado' : ''), $gz);
                        // cópia aberta de antes da cifra (06/12): vai para a lixeira do Drive
                        if ($cifrar) { try { $this->drive->lixeira("{$this->raiz}/$pasta/$id/$tabela.csv.gz"); } catch (\Throwable) {} }
                    }
                    $r['tabelas']++;
                    $r['linhas'] += $linhas;
                    $r['bytes'] += strlen($gz);
                } catch (\Throwable $e) {
                    $r['erros']["$id.$tabela"] = mb_substr($e->getMessage(), 0, 300);
                }
            }
            foreach ($pastas as $pasta) {
                $this->drive->enviar("{$this->raiz}/$pasta/$id/_colunas.json", (string)json_encode($colunas, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
                $this->drive->enviar("{$this->raiz}/$pasta/$id/_blocos.json", (string)json_encode($blocos, JSON_UNESCAPED_UNICODE));
            }
        }
        return $r;
    }

    /** Pasta da última exportação completa semanal (base do diferencial), ou null. */
    public function ultimaCompleta(): ?string
    {
        $nomes = array_values(array_filter($this->drive->listar("{$this->raiz}/Backups/Banco/Semanais"), fn($n) => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $n)));
        rsort($nomes, SORT_STRING);
        return $nomes ? "Backups/Banco/Semanais/{$nomes[0]}" : null;
    }

    /** A completa em $base tem os MD5 dos blocos da central (as anteriores a 09/12/2026 não têm)? */
    public function temBlocos(string $base): bool
    {
        try { return is_array(json_decode($this->drive->baixar("{$this->raiz}/$base/central/_blocos.json"), true)); }
        catch (\Throwable) { return false; }
    }

    /**
     * Diferencial em relação à completa em $base (ver o comentário da classe). Bases sem _blocos.json na completa
     * (anteriores ao diferencial) ficam de fora, com aviso.
     * @return array{base:string, tabelas:int, blocos:int, linhas:int, bytes:int, iguais:int, erros:array<string,string>, sem_base:list<string>}
     */
    public function exportarDiferencial(string $pasta, string $base, string $chavePublicaB64 = ''): array
    {
        $r = ['base' => $base, 'tabelas' => 0, 'blocos' => 0, 'linhas' => 0, 'bytes' => 0, 'iguais' => 0, 'erros' => [], 'sem_base' => []];
        foreach ($this->bases as $id => $db) {
            try { $antes = json_decode($this->drive->baixar("{$this->raiz}/$base/$id/_blocos.json"), true); }
            catch (\Throwable) { $antes = null; }
            if (!is_array($antes)) { $r['sem_base'][] = $id; continue; }
            $resumo = ['base' => $base, 'tabelas' => [], 'removidas' => []];
            $atuais = [];
            foreach ($db->query("select c.relname as tabela from pg_class c join pg_namespace n on n.oid = c.relnamespace
                    where n.nspname = 'diztudo' and c.relkind = 'r' order by c.relname") as $t) {
                $tabela = (string)$t['tabela'];
                $atuais[] = $tabela;
                $usar = array_values(array_filter(array_column($db->query("select column_name from information_schema.columns
                    where table_schema = 'diztudo' and table_name = ? order by ordinal_position", [$tabela]), 'column_name'),
                    fn($c) => !in_array($c, self::SEM_COLUNAS[$tabela] ?? [], true)));
                if (!$usar) continue;
                try {
                    $cifrar = in_array($tabela, self::CIFRADAS, true);
                    if ($cifrar && $chavePublicaB64 === '') continue;
                    $velho = $antes[$tabela] ?? null;
                    $novo = $this->blocos($db, $tabela, $usar, $velho['modo'] ?? null, (int)($velho['n'] ?? 0));
                    if ($velho !== null && ($velho['modo'] !== $novo['modo'] || $velho['chave'] !== $novo['chave'] || (int)$velho['n'] !== (int)$novo['n'])) $velho = null;
                    $vb = $velho['blocos'] ?? [];
                    $trocados = [];
                    foreach ($novo['blocos'] as $b => $h) if (($vb[$b] ?? null) !== $h) $trocados[] = (string)$b;
                    $removidos = array_values(array_map('strval', array_diff(array_keys($vb), array_keys($novo['blocos']))));
                    if ($velho !== null && !$trocados && !$removidos) { $r['iguais']++; continue; }
                    $linhas = 0;
                    if ($trocados || $velho === null) {
                        $onde = $velho === null ? '' : self::expressao($novo) . ' in (' . implode(', ', array_map(fn($b) => $novo['modo'] === 'inteira' ? '0' : (string)(int)$b, $trocados)) . ')';
                        [$csv, $linhas] = $this->csv($db, $tabela, $usar, $onde);
                        $gz = (string)gzencode($csv, 6);
                        unset($csv);
                        if ($cifrar) $gz = sodium_crypto_box_seal($gz, (string)base64_decode($chavePublicaB64, true));
                        $this->drive->enviar("{$this->raiz}/$pasta/$id/$tabela.csv.gz" . ($cifrar ? '.cifrado' : ''), $gz);
                        $r['bytes'] += strlen($gz);
                    }
                    $resumo['tabelas'][$tabela] = ['modo' => $novo['modo'], 'chave' => $novo['chave'], 'n' => $novo['n'], 'expressao' => self::expressao($novo),
                        'inteira' => $velho === null, 'trocados' => $trocados, 'removidos' => $removidos, 'linhas' => $linhas];
                    $r['tabelas']++;
                    $r['blocos'] += count($trocados) + count($removidos);
                    $r['linhas'] += $linhas;
                } catch (\Throwable $e) {
                    $r['erros']["$id.$tabela"] = mb_substr($e->getMessage(), 0, 300);
                }
            }
            $resumo['removidas'] = array_values(array_diff(array_keys($antes), $atuais));
            $this->drive->enviar("{$this->raiz}/$pasta/$id/_diferencial.json", (string)json_encode($resumo, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        }
        return $r;
    }

    /**
     * MD5 de cada bloco da tabela, calculado no banco. Modo: faixa (chave primária inteira de uma coluna: chave div 1000),
     * hash (outra chave: resíduo do hash da chave por n blocos, com n fixado na completa) ou inteira (sem chave: um bloco).
     * @return array{modo:string, chave:list<string>, n:int, blocos:array<string,string>}
     */
    private function blocos(Database $db, string $tabela, array $colunas, ?string $modo = null, int $n = 0): array
    {
        $pk = $this->chave($db, $tabela);
        $tipos = $pk ? array_column($db->query("select column_name, data_type from information_schema.columns where table_schema = 'diztudo' and table_name = ?", [$tabela]), 'data_type', 'column_name') : [];
        $calc = !$pk ? 'inteira' : (count($pk) === 1 && in_array($tipos[$pk[0]] ?? '', ['smallint', 'integer', 'bigint'], true) ? 'faixa' : 'hash');
        if ($modo === null || $modo !== $calc) $modo = $calc;
        if ($modo === 'hash' && $n <= 0) $n = max(1, (int)ceil((int)$db->one("select count(*) as n from diztudo.\"$tabela\"")['n'] / self::BLOCO));
        if ($modo !== 'hash') $n = 0;
        $d = ['modo' => $modo, 'chave' => $pk, 'n' => $n, 'blocos' => []];
        $lista = implode(', ', array_map([self::class, 'q'], $colunas));
        $ordem = $pk ? implode(', ', array_map([self::class, 'q'], $pk)) : $lista;
        foreach ($db->query('select ' . self::expressao($d) . " as b, md5(string_agg(md5(row($lista)::text), '' order by $ordem)) as h
                from diztudo.\"$tabela\" group by 1") as $l) $d['blocos'][(string)$l['b']] = (string)$l['h'];
        ksort($d['blocos'], SORT_NATURAL);
        return $d;
    }

    /** Expressão SQL do bloco de uma linha (a mesma serve para apagar os blocos na restauração). */
    public static function expressao(array $d): string
    {
        $pk = array_map([self::class, 'q'], $d['chave']);
        return match ($d['modo']) {
            'faixa' => "({$pk[0]} / " . self::BLOCO . ')',
            'hash' => 'mod(abs(hashtext(row(' . implode(', ', $pk) . ')::text)::bigint), ' . (int)$d['n'] . ')',
            default => '0',
        };
    }

    private static function q(string $c): string { return '"' . str_replace('"', '""', $c) . '"'; }

    /** @return list<string> colunas da chave primária, na ordem */
    private function chave(Database $db, string $tabela): array
    {
        return array_column($db->query("select a.attname from pg_index i join pg_attribute a on a.attrelid = i.indrelid and a.attnum = any(i.indkey)
            where i.indrelid = ('diztudo.\"' || ? || '\"')::regclass and i.indisprimary order by array_position(i.indkey::int2[], a.attnum)", [$tabela]), 'attname');
    }

    /** Mantém as $n pastas mais recentes (nomes em ordem de data) e põe as outras na lixeira. @return int apagadas */
    public function reter(string $pasta, int $n): int
    {
        $nomes = $this->drive->listar("{$this->raiz}/$pasta");
        rsort($nomes, SORT_STRING);
        $apagadas = 0;
        foreach (array_slice($nomes, $n) as $velha) if ($this->drive->lixeira("{$this->raiz}/$pasta/$velha")) $apagadas++;
        return $apagadas;
    }

    /**
     * git bundle do repositório, se mudou desde o último (pela lista de referências). @return array{enviado:bool, bytes?:int, refs:string}
     */
    public function bundle(string $repositorio, string $ultimoRefs, string $nome): array
    {
        $refs = self::rodar(['git', '-C', $repositorio, 'show-ref'], $codigo);
        if ($codigo !== 0) throw new \RuntimeException('git show-ref falhou: ' . mb_substr($refs, 0, 200));
        $hash = sha1($refs);
        if ($hash === $ultimoRefs) return ['enviado' => false, 'refs' => $hash];
        $tmp = tempnam(sys_get_temp_dir(), 'bundle');
        try {
            $saida = self::rodar(['git', '-C', $repositorio, 'bundle', 'create', $tmp, '--all'], $codigo);
            if ($codigo !== 0) throw new \RuntimeException('git bundle falhou: ' . mb_substr($saida, 0, 200));
            $corpo = (string)file_get_contents($tmp);
            $this->drive->enviar("{$this->raiz}/Backups/Codigo/$nome.bundle", $corpo);
            return ['enviado' => true, 'bytes' => strlen($corpo), 'refs' => $hash];
        } finally {
            @unlink($tmp);
        }
    }

    /** Cópia cifrada do config.php (só quem tem a chave privada abre). @return array{enviado:bool, hash:string} */
    public function config(string $arquivo, string $chavePublicaB64, string $ultimoHash, string $nome, bool $forcar): array
    {
        $conteudo = (string)file_get_contents($arquivo);
        $hash = hash('sha256', $conteudo);
        if (!$forcar && $hash === $ultimoHash) return ['enviado' => false, 'hash' => $hash];
        $publica = base64_decode($chavePublicaB64, true);
        if ($publica === false || strlen($publica) !== SODIUM_CRYPTO_BOX_PUBLICKEYBYTES) throw new \RuntimeException('chave pública do backup do config.php inválida');
        $this->drive->enviar("{$this->raiz}/Backups/Config/$nome.php.cifrado", sodium_crypto_box_seal($conteudo, $publica));
        return ['enviado' => true, 'hash' => $hash];
    }

    /** Par de chaves para o backup do config.php. @return array{publica:string, privada:string} em base64 */
    public static function gerarChaves(): array
    {
        $par = sodium_crypto_box_keypair();
        return ['publica' => base64_encode(sodium_crypto_box_publickey($par)), 'privada' => base64_encode($par)];
    }

    /** Abre uma cópia cifrada com a chave privada (o par inteiro, em base64, como gerarChaves devolve). */
    public static function decifrar(string $cifrado, string $privadaB64): string
    {
        $par = base64_decode($privadaB64, true);
        $r = $par !== false ? sodium_crypto_box_seal_open($cifrado, $par) : false;
        if ($r === false) throw new \RuntimeException('chave privada não abre esta cópia');
        return $r;
    }

    /** @return array{0:string, 1:int} CSV com cabeçalho, linhas */
    private function csv(Database $db, string $tabela, array $colunas, string $onde = ''): array
    {
        $out = fopen('php://temp', 'w+');
        fputcsv($out, $colunas, ',', '"', '');
        $lista = implode(', ', array_map(fn($c) => '"' . str_replace('"', '""', $c) . '"', $colunas));
        // ordem estável entre as páginas: a chave primária (com "order by 1", empates na primeira coluna podiam repetir ou
        // pular linhas de uma página para outra); sem chave, todas as colunas
        $pk = $this->chave($db, $tabela);
        $ordem = $pk ? implode(', ', array_map(fn($c) => '"' . str_replace('"', '""', $c) . '"', $pk)) : $lista;
        $n = 0;
        for ($offset = 0; ; $offset += self::LOTE) {
            $linhas = $db->query("select $lista from diztudo.\"$tabela\"" . ($onde !== '' ? " where $onde" : '') . " order by $ordem limit " . self::LOTE . " offset $offset");
            foreach ($linhas as $l) {
                fputcsv($out, array_map(fn($v) => is_bool($v) ? ($v ? 't' : 'f') : (is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : $v), array_values($l)), ',', '"', '');
                $n++;
            }
            if (count($linhas) < self::LOTE) break;
        }
        rewind($out);
        $csv = (string)stream_get_contents($out);
        fclose($out);
        return [$csv, $n];
    }

    private static function rodar(array $cmd, ?int &$codigo): string
    {
        $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $t);
        if (!is_resource($p)) { $codigo = -1; return 'proc_open falhou'; }
        $s = stream_get_contents($t[1]) . stream_get_contents($t[2]);
        fclose($t[1]);
        fclose($t[2]);
        $codigo = proc_close($p);
        return (string)$s;
    }
}
