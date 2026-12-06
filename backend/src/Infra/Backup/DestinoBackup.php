<?php
declare(strict_types=1);

namespace DizTudo\Infra\Backup;

/** Serviço que recebe a cópia de segurança dos PDFs (Dropbox agora; Google Drive depois). */
interface DestinoBackup
{
    /** Nome gravado em acervo_backups.destino. */
    public function nome(): string;

    /** Grava (ou substitui) o arquivo no caminho. Lança ErroBackup; com $parar = true, não adianta seguir com outros arquivos. */
    public function enviar(string $caminho, string $corpo): void;

    /**
     * Envia vários arquivos de uma vez (em paralelo, quando o serviço permite).
     * @param array<string, string> $arquivos caminho => conteúdo
     * @return array<string, ?string> caminho => null (enviado) ou a mensagem de erro daquele arquivo
     * Lança ErroBackup com $parar = true quando o problema é geral (sem espaço, sem autorização).
     */
    public function enviarVarios(array $arquivos, int $simultaneos = 6): array;

    /** Move um arquivo já enviado. Devolve false se a origem não existe mais (o arquivo deve ser enviado de novo). */
    public function mover(string $de, string $para): bool;
}
