<?php
declare(strict_types=1);

namespace DizTudo\Infra\Pdf;

/** Extrai o texto de um PDF com o pdftotext (poppler) do servidor, quando existir. */
final class ExtratorPdf
{
    public function __construct(private readonly ?string $binario)
    {
    }

    public static function doServidor(): self
    {
        if (!function_exists('proc_open')) return new self(null);
        foreach (['/usr/bin/pdftotext', '/usr/local/bin/pdftotext', '/bin/pdftotext'] as $b) {
            if (is_file($b) && is_executable($b)) return new self($b);
        }
        return new self(null);
    }

    public function disponivel(): bool
    {
        return $this->binario !== null;
    }

    /** @return array{texto:string, paginas:int} */
    public function extrair(string $pdf): array
    {
        if (!$this->binario) throw new \RuntimeException('pdftotext indisponível');
        $arq = tempnam(sys_get_temp_dir(), 'dz');
        file_put_contents($arq, $pdf);
        try {
            $p = proc_open([$this->binario, '-layout', '-enc', 'UTF-8', $arq, '-'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubos);
            if (!is_resource($p)) throw new \RuntimeException('não foi possível rodar o pdftotext');
            $texto = stream_get_contents($tubos[1]);
            $erro = stream_get_contents($tubos[2]);
            fclose($tubos[1]);
            fclose($tubos[2]);
            $rc = proc_close($p);
            if ($rc !== 0) throw new \RuntimeException('pdftotext falhou: ' . mb_substr(trim($erro), 0, 200));
        } finally {
            @unlink($arq);
        }
        $texto = preg_replace('/[ \t]+\n/', "\n", (string)$texto);
        return ['texto' => trim($texto), 'paginas' => max(1, substr_count($texto, "\f"))];
    }
}
