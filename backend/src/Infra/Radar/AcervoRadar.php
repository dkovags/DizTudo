<?php
declare(strict_types=1);
namespace DizTudo\Infra\Radar;

use DizTudo\Application\Config;
use DizTudo\Infra\Armazenamento\ClienteS3;

final class AcervoRadar
{
    public static function abrir(Config $config): ClienteS3
    {
        $b='armazenamento_radar';
        return new ClienteS3((string)$config->exigir("$b.endpoint"),(string)$config->get("$b.regiao",'us-east-1'),
            (string)$config->exigir("$b.chave"),(string)$config->exigir("$b.segredo"),(string)$config->exigir("$b.bucket"));
    }
}
