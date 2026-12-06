<?php
declare(strict_types=1);

namespace DizTudo\Infra\Backup;

/**
 * Pequenos arquivos JSON na pasta config/ do servidor (fora do Git, permissão 600), para o que nasce de uma autorização
 * feita pelo navegador, como o refresh token do Dropbox. O config.php continua com a chave e o segredo do app.
 */
final class ArquivoSegredo
{
    public function __construct(private readonly string $arquivo)
    {
    }

    public function ler(): ?array
    {
        if (!is_file($this->arquivo)) return null;
        $j = json_decode((string)file_get_contents($this->arquivo), true);
        return is_array($j) ? $j : null;
    }

    public function gravar(array $dados): void
    {
        $tmp = $this->arquivo . '.tmp';
        if (file_put_contents($tmp, json_encode($dados, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)) === false) {
            throw new \RuntimeException('não consegui gravar ' . basename($this->arquivo));
        }
        @chmod($tmp, 0600);
        rename($tmp, $this->arquivo);
    }

    public function apagar(): void
    {
        if (is_file($this->arquivo)) unlink($this->arquivo);
    }
}
