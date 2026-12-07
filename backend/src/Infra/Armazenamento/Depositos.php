<?php
declare(strict_types=1);

namespace DizTudo\Infra\Armazenamento;

use DizTudo\Application\Config;
use DizTudo\Domain\RegrasAcervo;
use DizTudo\Infra\Db\Database;
use DizTudo\Repository\AcervoRepository;

/**
 * Armazenamentos (S3) de cada banca, cada um num projeto do Neon. Cada banca pode ter vários depósitos em sequência
 * (ordem 1, 2, ...), usados quando o anterior enche.
 *
 * Registro único em diztudo.acervo_armazenamentos (migração 023): banca, ordem, endereço, prioridade de CPU e tarefa
 * própria. As credenciais ficam fora do banco: em config/armazenamentos.php (servidor, fora do Git, permissão 600) ou num
 * bloco do config.php ('credencial' = 'config:<bloco>'); chave e segredo no banco só valem até a limpeza final.
 * Os blocos antigos do config.php ('armazenamento' da Cebraspe e 'armazenamento_<banca>') continuam valendo enquanto não
 * estiverem no registro; o comando `depositos` os registra.
 */
final class Depositos
{
    /** Bloco do config.php de cada banca, no formato antigo. */
    public static function blocoDaBanca(string $banca): string
    {
        return $banca === 'cebraspe' ? 'armazenamento' : "armazenamento_$banca";
    }

    /** Credenciais lidas de config/armazenamentos.php: banca => ordem => [chave, segredo]. */
    private static function doArquivo(Config $config): array
    {
        $a = $config->get('armazenamentos_arquivo', []);
        return is_array($a) ? $a : [];
    }

    /**
     * @return array{armazenamentos: array<string, array<int, ClienteS3>>, disparar: array<string, string>, prioridades: array<string, int>}
     */
    public static function montar(Config $config, AcervoRepository $repo): array
    {
        $s3De = fn(string $bloco) => new ClienteS3((string)$config->get("$bloco.endpoint"), (string)$config->get("$bloco.regiao", 'us-east-1'),
            (string)$config->exigir("$bloco.chave"), (string)$config->exigir("$bloco.segredo"), (string)$config->get("$bloco.bucket", 'provas'));
        $arquivo = self::doArquivo($config);
        $armazenamentos = [];
        $disparar = [];
        $prioridades = [];
        // blocos do config.php (formato antigo): continuam com precedência na ordem 1, como sempre foi
        $compartilhado = $config->get('armazenamento_compartilhado.endpoint') ? $s3De('armazenamento_compartilhado') : null;
        foreach (RegrasAcervo::BANCAS as $banca) {
            $bloco = self::blocoDaBanca($banca);
            if ($config->get("$bloco.endpoint")) $armazenamentos[$banca][1] = $s3De($bloco);
            elseif ($compartilhado && in_array($banca, (array)$config->get('armazenamento_compartilhado.bancas', []), true)) $armazenamentos[$banca][1] = $compartilhado;
        }
        // registro do banco: os demais depósitos, a tarefa própria e a prioridade
        foreach ($repo->armazenamentosDoBanco() as $a) {
            $b = (string)$a['banca'];
            $ordem = (int)($a['ordem'] ?? 1);
            if (!in_array($b, RegrasAcervo::BANCAS, true)) continue;
            $cred = self::credencial($config, $arquivo, $a);
            if ($cred === null) continue;
            $armazenamentos[$b][$ordem] ??= new ClienteS3((string)$a['endpoint'], (string)$a['regiao'], $cred[0], $cred[1], (string)$a['bucket']);
            if (in_array($a['disparar'], [true, 't', 'true', 1, '1'], true)) $disparar[$b] = $b;
            if (isset($a['prioridade'])) $prioridades[$b] = max($prioridades[$b] ?? 1, (int)$a['prioridade']);
        }
        foreach ($armazenamentos as $b => $lista) ksort($armazenamentos[$b]);
        return ['armazenamentos' => $armazenamentos, 'disparar' => $disparar, 'prioridades' => $prioridades];
    }

    /** Chave e segredo de um depósito do registro: arquivo, bloco do config.php ou (até a limpeza) o próprio banco. */
    private static function credencial(Config $config, array $arquivo, array $a): ?array
    {
        $f = $arquivo[(string)$a['banca']][(int)($a['ordem'] ?? 1)] ?? null;
        if (is_array($f) && ($f['chave'] ?? '') !== '' && ($f['segredo'] ?? '') !== '') return [(string)$f['chave'], (string)$f['segredo']];
        $origem = (string)($a['credencial'] ?? 'banco');
        if (str_starts_with($origem, 'config:')) {
            $bloco = substr($origem, 7);
            $c = (string)$config->get("$bloco.chave", '');
            $s = (string)$config->get("$bloco.segredo", '');
            if ($c !== '' && $s !== '') return [$c, $s];
        }
        if (($a['chave'] ?? '') !== '' && ($a['segredo'] ?? '') !== '') return [(string)$a['chave'], (string)$a['segredo']];
        return null;
    }

    /**
     * Passo único (idempotente) para o registro único: registra os blocos antigos do config.php e leva as credenciais que
     * estão no banco para config/armazenamentos.php, conferindo cada depósito (um objeto conhecido precisa existir, ou um
     * arquivo de conferência é gravado e lido de volta) antes de marcar 'arquivo'. Nunca imprime credenciais.
     * @return array{registrados:list<string>, exportados:list<string>, falhas:list<string>}
     */
    public static function organizar(Config $config, Database $db, AcervoRepository $repo, string $arquivoDestino, callable $log): array
    {
        $r = ['registrados' => [], 'exportados' => [], 'falhas' => []];
        $linhas = $repo->armazenamentosDoBanco();
        if ($linhas && !array_key_exists('credencial', $linhas[0])) {
            $r['falhas'][] = 'migração 023 ainda não aplicada';
            return $r;
        }
        $temLinha = [];
        foreach ($linhas as $a) $temLinha[$a['banca'] . ':' . (int)$a['ordem']] = true;
        $proprias = (array)$config->get('acervo.tarefas_proprias', ['cebraspe', 'fcc', 'fgv']);
        $prio = ['cebraspe' => 3, 'fcc' => 2] + (array)$config->get('acervo.prioridades', []);
        // 1. blocos do config.php fora do registro
        foreach (RegrasAcervo::BANCAS as $banca) {
            $bloco = self::blocoDaBanca($banca);
            if (!$config->get("$bloco.endpoint")) continue;
            if (isset($temLinha["$banca:1"])) {
                foreach ($linhas as $a) if ($a['banca'] === $banca && (int)$a['ordem'] === 1 && rtrim((string)$a['endpoint'], '/') !== rtrim((string)$config->get("$bloco.endpoint"), '/'))
                    $r['falhas'][] = "$banca:1: o bloco $bloco do config.php aponta para outro endereço que o registro (vale o do config.php)";
                continue;
            }
            $db->execute('insert into diztudo.acervo_armazenamentos (banca, ordem, endpoint, regiao, bucket, chave, segredo, credencial, disparar, prioridade)
                values (?, 1, ?, ?, ?, null, null, ?, ?, ?) on conflict do nothing',
                [$banca, (string)$config->get("$bloco.endpoint"), (string)$config->get("$bloco.regiao", 'us-east-1'), (string)$config->get("$bloco.bucket", 'provas'),
                 "config:$bloco", in_array($banca, $proprias, true) ? 'true' : 'false', max(1, min(3, (int)($prio[$banca] ?? 1)))]);
            $r['registrados'][] = $banca;
        }
        // 2. credenciais do banco para o arquivo
        $existente = is_file($arquivoDestino) ? (require $arquivoDestino) : [];
        $novo = is_array($existente) ? $existente : [];
        $exportar = [];
        foreach ($linhas as $a) {
            if (($a['credencial'] ?? 'banco') !== 'banco' || ($a['chave'] ?? '') === '' || ($a['segredo'] ?? '') === '') continue;
            $novo[(string)$a['banca']][(int)$a['ordem']] = ['chave' => (string)$a['chave'], 'segredo' => (string)$a['segredo']];
            $exportar[] = $a;
        }
        if (!$exportar) return $r;
        $tmp = $arquivoDestino . '.novo';
        $antes = umask(0077);
        $ok = file_put_contents($tmp, "<?php\n// Credenciais dos armazenamentos do acervo (banca => ordem => chave e segredo). Fora do Git; gerado por `acervo.php depositos`.\nreturn " . var_export($novo, true) . ";\n") !== false;
        umask($antes);
        if (!$ok || !@chmod($tmp, 0600)) { @unlink($tmp); $r['falhas'][] = 'não consegui gravar ' . basename($arquivoDestino); return $r; }
        $lido = require $tmp;
        if ($lido !== $novo || !rename($tmp, $arquivoDestino)) { @unlink($tmp); $r['falhas'][] = 'arquivo gravado não confere'; return $r; }
        // 3. confere cada depósito com as credenciais do arquivo e marca
        foreach ($exportar as $a) {
            $id = $a['banca'] . ':' . (int)$a['ordem'];
            $c = $novo[(string)$a['banca']][(int)$a['ordem']];
            try {
                $s3 = new ClienteS3((string)$a['endpoint'], (string)$a['regiao'], $c['chave'], $c['segredo'], (string)$a['bucket']);
                $obj = $db->one('select objeto from diztudo.acervo_arquivos where banca = ? and deposito = ? and objeto is not null and pdf_status = \'guardado\' limit 1',
                    [(string)$a['banca'], (int)$a['ordem']])['objeto'] ?? null;
                if ($obj === null) { $obj = '_conferencia/' . (string)$a['banca'] . '.txt'; $s3->guardar($obj, 'ok ' . date('c'), 'text/plain'); }
                if (!$s3->existe((string)$obj)) throw new \RuntimeException('objeto de conferência não encontrado');
                $db->execute("update diztudo.acervo_armazenamentos set credencial = 'arquivo', conferido_em = now() where banca = ? and ordem = ?",
                    [(string)$a['banca'], (int)$a['ordem']]);
                $r['exportados'][] = $id;
            } catch (\Throwable $e) {
                $r['falhas'][] = "$id: " . mb_substr($e->getMessage(), 0, 120);
            }
        }
        $log('depósitos: ' . json_encode($r, JSON_UNESCAPED_UNICODE));
        return $r;
    }
}
