<?php
declare(strict_types=1);

namespace DizTudo\Infra\Armazenamento;

use DizTudo\Application\Config;
use DizTudo\Domain\RegrasAcervo;
use DizTudo\Repository\AcervoRepository;

/**
 * Armazenamentos (S3) de cada banca, cada um num projeto do Neon: 'armazenamento' (Cebraspe) e 'armazenamento_<banca>'
 * no config.php, mais os cadastrados em diztudo.acervo_armazenamentos (o config.php tem precedência). Cada banca pode ter
 * vários depósitos em sequência (ordem 1, 2, ...), usados quando o anterior enche. Bancas pequenas podem dividir um só,
 * 'armazenamento_compartilhado' com a lista 'bancas'.
 */
final class Depositos
{
    /** @return array{armazenamentos: array<string, array<int, ClienteS3>>, disparar: array<string, string>} */
    public static function montar(Config $config, AcervoRepository $repo): array
    {
        $s3De = fn(string $chave) => new ClienteS3((string)$config->get("$chave.endpoint"), (string)$config->get("$chave.regiao"),
            (string)$config->exigir("$chave.chave"), (string)$config->exigir("$chave.segredo"), (string)$config->get("$chave.bucket", 'provas'));
        $compartilhado = $config->get('armazenamento_compartilhado.endpoint') ? $s3De('armazenamento_compartilhado') : null;
        $armazenamentos = [];
        foreach (RegrasAcervo::BANCAS as $banca) {
            $chave = $banca === 'cebraspe' ? 'armazenamento' : "armazenamento_$banca";
            if ($config->get("$chave.endpoint")) $armazenamentos[$banca] = [1 => $s3De($chave)];
            elseif ($compartilhado && in_array($banca, (array)$config->get('armazenamento_compartilhado.bancas', []), true)) $armazenamentos[$banca] = [1 => $compartilhado];
        }
        $disparar = [];
        foreach ($repo->armazenamentosDoBanco() as $a) {
            $b = (string)$a['banca'];
            $ordem = (int)($a['ordem'] ?? 1);
            if (!in_array($b, RegrasAcervo::BANCAS, true)) continue;
            $armazenamentos[$b][$ordem] ??= new ClienteS3((string)$a['endpoint'], (string)$a['regiao'], (string)$a['chave'], (string)$a['segredo'], (string)$a['bucket']);
            if (in_array($a['disparar'], [true, 't', 'true', 1, '1'], true)) $disparar[$b] = $b;
        }
        foreach ($armazenamentos as $b => $lista) ksort($armazenamentos[$b]);
        return ['armazenamentos' => $armazenamentos, 'disparar' => $disparar];
    }
}
