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

    /** Move um arquivo já enviado. Devolve false se a origem não existe mais (o arquivo deve ser enviado de novo). */
    public function mover(string $de, string $para): bool;
}
