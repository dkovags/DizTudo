<?php
declare(strict_types=1);

namespace DizTudo\Infra\Pdf;

/**
 * Instala o pdftotext do Xpdf (xpdfreader.com, "Xpdf command line tools", Linux 64 bits) em ~/bin/pdftotext, fora do
 * public_html e do Git, com autorização do Diego (06/12/2026). Baixa o pacote oficial, confere a soma SHA-256 do
 * pacote e a do binário (o pacote 4.06 teve a assinatura GPG conferida contra a chave do Xpdf, impressão digital
 * A560 06CA 75CF 8B13 FA2F 120D F482 5F53 9727 1342), grava num arquivo temporário, dá permissão 755, confere se roda
 * e só então põe no lugar (rename, para nenhuma tarefa rodar um arquivo pela metade). Se não rodar no servidor (falta
 * de biblioteca), apaga e espera um dia para tentar de novo; a extração segue pelo pdf.js.
 */
final class InstaladorPdftotext
{
    public const VERSAO = '4.06';
    public const URL = 'https://dl.xpdfreader.com/xpdf-tools-linux-4.06.tar.gz';
    public const SHA_PACOTE = '940c137cbd1856e45813da1a25c12e8dd3dc8997b8ea735feb858684603031e3';
    public const MEMBRO = 'xpdf-tools-linux-4.06/bin64/pdftotext';
    public const SHA_BINARIO = '0d461a0914f5b87da1c2f008b2d0d52b7fef4d29d7f0d9c09441afe90ff2700b';
    private const ESPERA_FALHA = 86400;
    private const MAX_BYTES = 40_000_000;

    /** @param ?\Closure(string):string $baixar URL → conteúdo (testes); padrão: curl */
    public function __construct(private readonly string $destino, private readonly ?\Closure $baixar = null)
    {
    }

    public static function padrao(): self
    {
        $casa = getenv('HOME') ?: (function_exists('posix_getpwuid') ? (posix_getpwuid(posix_geteuid())['dir'] ?? '') : '');
        return new self(rtrim((string)$casa, '/') . '/bin/pdftotext');
    }

    public function destino(): string
    {
        return $this->destino;
    }

    /** Já está no lugar, é o binário conferido e roda. */
    public function instalado(): bool
    {
        return is_file($this->destino) && is_executable($this->destino) && hash_file('sha256', $this->destino) === self::SHA_BINARIO;
    }

    /**
     * Instala se faltar. @return array{situacao:string, detalhe?:string} situacao: instalado | ja_instalado | aguardando | falhou
     */
    public function garantir(): array
    {
        if ($this->instalado()) return ['situacao' => 'ja_instalado'];
        $marca = $this->destino . '.falhou';
        if (is_file($marca) && time() - (int)filemtime($marca) < self::ESPERA_FALHA) {
            return ['situacao' => 'aguardando', 'detalhe' => trim((string)file_get_contents($marca))];
        }
        try {
            $this->instalar();
            @unlink($marca);
            return ['situacao' => 'instalado', 'detalhe' => $this->destino];
        } catch (\Throwable $e) {
            @file_put_contents($marca, date('c') . ' ' . $e->getMessage());
            return ['situacao' => 'falhou', 'detalhe' => $e->getMessage()];
        }
    }

    private function instalar(): void
    {
        $pasta = dirname($this->destino);
        if (!is_dir($pasta) && !@mkdir($pasta, 0755, true)) throw new \RuntimeException("não foi possível criar $pasta");
        $pacote = ($this->baixar ?? self::curl(...))(self::URL);
        if (hash('sha256', $pacote) !== self::SHA_PACOTE) throw new \RuntimeException('soma SHA-256 do pacote não confere');
        $tgz = tempnam(sys_get_temp_dir(), 'xpdf');
        try {
            file_put_contents($tgz, $pacote);
            unset($pacote);
            $bin = self::extrair($tgz, self::MEMBRO);
        } finally {
            @unlink($tgz);
        }
        if (hash('sha256', $bin) !== self::SHA_BINARIO) throw new \RuntimeException('soma SHA-256 do binário não confere');
        $tmp = $this->destino . '.novo';
        if (file_put_contents($tmp, $bin) !== strlen($bin)) throw new \RuntimeException("não foi possível gravar $tmp");
        chmod($tmp, 0755);
        $versao = self::rodar([$tmp, '-v']);
        if (!str_contains($versao, 'pdftotext version ' . self::VERSAO)) {
            @unlink($tmp);
            throw new \RuntimeException('o binário não rodou no servidor: ' . mb_substr(trim($versao), 0, 200));
        }
        if (!rename($tmp, $this->destino)) { @unlink($tmp); throw new \RuntimeException("não foi possível pôr em {$this->destino}"); }
    }

    /** Um arquivo de dentro do .tar.gz, pelo tar do sistema ou, sem ele, pelo PharData. */
    private static function extrair(string $tgz, string $membro): string
    {
        $tar = is_executable('/bin/tar') ? '/bin/tar' : (is_executable('/usr/bin/tar') ? '/usr/bin/tar' : null);
        if ($tar && function_exists('proc_open')) {
            $p = proc_open([$tar, '-xzOf', $tgz, $membro], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $t);
            if (is_resource($p)) {
                $saida = (string)stream_get_contents($t[1]);
                fclose($t[1]);
                fclose($t[2]);
                if (proc_close($p) === 0 && $saida !== '') return $saida;
            }
        }
        if (class_exists(\PharData::class)) {
            $f = new \PharData($tgz);
            return (string)file_get_contents($f[$membro]->getPathname());
        }
        throw new \RuntimeException('sem tar nem PharData para abrir o pacote');
    }

    /** Saída e erro juntos (o -v do pdftotext sai com código 99, então o código não serve de critério). */
    private static function rodar(array $cmd): string
    {
        $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $t);
        if (!is_resource($p)) return 'proc_open falhou';
        $s = stream_get_contents($t[1]) . stream_get_contents($t[2]);
        fclose($t[1]);
        fclose($t[2]);
        proc_close($p);
        return (string)$s;
    }

    private static function curl(string $url): string
    {
        $c = curl_init($url);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3,
            CURLOPT_TIMEOUT => 180, CURLOPT_CONNECTTIMEOUT => 20, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_USERAGENT => 'DizTudo/1.0 (estudo pessoal; kovags.com)',
            CURLOPT_NOPROGRESS => false,
            CURLOPT_XFERINFOFUNCTION => fn($c, $total, $baixado) => $baixado > self::MAX_BYTES ? 1 : 0]);
        $r = curl_exec($c);
        $codigo = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        $erro = curl_error($c);
        curl_close($c);
        if (!is_string($r) || $codigo !== 200) throw new \RuntimeException("download falhou (HTTP $codigo) $erro");
        return $r;
    }
}
