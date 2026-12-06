<?php
declare(strict_types=1);

namespace DizTudo\Infra\Pdf;

/**
 * Extrai o texto de um PDF com o pdftotext (o do Xpdf, que a tarefa de manutenção instala em ~/bin, ou o do sistema) ou,
 * na falta dele, com o pdf.js empacotado em bin/pdftexto.mjs, rodando no Node da hospedagem.
 */
final class ExtratorPdf
{
    public function __construct(private readonly ?string $binario, private readonly ?string $node = null)
    {
    }

    public static function doServidor(): self
    {
        if (!function_exists('proc_open')) return new self(null);
        // pdftotext (poppler ou Xpdf, binário estático): umas 5 vezes mais rápido que o pdf.js. Na hospedagem compartilhada não
        // há o do sistema; um binário estático pode ser posto em bin/pdftotext (fora do Git) ou em ~/bin/pdftotext.
        $casa = getenv('HOME') ?: (function_exists('posix_getpwuid') ? (posix_getpwuid(posix_geteuid())['dir'] ?? '') : '');
        foreach ([dirname(__DIR__, 3) . '/bin/pdftotext', $casa !== '' ? "$casa/bin/pdftotext" : '', '/usr/bin/pdftotext', '/usr/local/bin/pdftotext', '/bin/pdftotext'] as $b) {
            if ($b === '') continue;
            if (is_file($b) && is_executable($b)) return new self($b);
        }
        $nodes = array_merge(
            array_reverse(glob('/opt/alt/alt-nodejs*/root/usr/bin/node') ?: []),
            array_reverse(glob('/opt/cpanel/ea-nodejs*/bin/node') ?: []),
            ['/usr/bin/node', '/usr/local/bin/node']);
        usort($nodes, fn($a, $b) => strnatcmp($b, $a));   // versão mais nova primeiro
        foreach ($nodes as $n) {
            if (is_file($n) && is_executable($n) && is_file(self::script())) return new self(null, $n);
        }
        return new self(null);
    }

    public static function script(): string
    {
        return dirname(__DIR__, 3) . '/bin/pdftexto.mjs';
    }

    public function descricao(): string
    {
        return $this->binario ? "pdftotext ($this->binario)" : ($this->node ? "pdf.js no Node ($this->node)" : 'nenhum');
    }

    public function disponivel(): bool
    {
        return $this->binario !== null || $this->node !== null;
    }

    /** @return array{texto:string, paginas:int} */
    public function extrair(string $pdf): array
    {
        if (!$this->disponivel()) throw new \RuntimeException('nenhum extrator de PDF no servidor');
        $arq = tempnam(sys_get_temp_dir(), 'dz');
        file_put_contents($arq, $pdf);
        try {
            // Node com o mínimo de threads: na hospedagem, threads contam no limite de processos da conta, e com várias bancas
            // extraindo ao mesmo tempo o Node chegava a falhar ao criar as suas ("WorkerThreadsTaskRunner ... Assertion failed")
            // -raw: ordem do conteúdo do PDF, como o pdf.js (o -layout põe as duas colunas do caderno lado a lado na mesma linha)
            $cmd = $this->binario ? [$this->binario, '-q', '-raw', '-enc', 'UTF-8', $arq, '-'] : [$this->node, '--v8-pool-size=1', self::script(), $arq];
            $env = $this->binario ? null : array_merge(getenv(), ['UV_THREADPOOL_SIZE' => '1']);
            $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubos, null, $env);
            if (!is_resource($p)) throw new \RuntimeException('não foi possível rodar o pdftotext');
            $texto = stream_get_contents($tubos[1]);
            $erro = stream_get_contents($tubos[2]);
            fclose($tubos[1]);
            fclose($tubos[2]);
            $rc = proc_close($p);
            if ($rc !== 0) throw new \RuntimeException('extração falhou: ' . mb_substr(trim($erro), 0, 200));
        } finally {
            @unlink($arq);
        }
        if (!$this->binario) {
            $j = json_decode((string)$texto, true);
            if (!is_array($j) || !isset($j['texto'])) throw new \RuntimeException('extração devolveu algo inesperado');
            return ['texto' => self::limpar((string)$j['texto']), 'paginas' => (int)($j['paginas'] ?? 1)];
        }
        $texto = preg_replace('/[ \t]+\n/', "\n", (string)$texto);
        return ['texto' => self::limpar($texto), 'paginas' => self::paginas($texto)];
    }

    /** Páginas pela quebra \f: o poppler põe uma depois de cada página; o Xpdf não põe depois da última. */
    public static function paginas(string $texto): int
    {
        $partes = explode("\f", $texto);
        if (count($partes) > 1 && trim((string)end($partes)) === '') array_pop($partes);
        return max(1, count($partes));
    }

    /** Tira caracteres que o Postgres não aceita em texto (NUL) e controles soltos; mantém \t, \n e \f (quebra de página). */
    public static function limpar(string $t): string
    {
        $t = mb_convert_encoding($t, 'UTF-8', 'UTF-8');
        return trim((string)preg_replace('/[\x00-\x08\x0B\x0E-\x1F\x7F]/u', '', $t));
    }
}
