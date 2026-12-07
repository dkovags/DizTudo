<?php
declare(strict_types=1);

namespace DizTudo\Domain;

/** Leitura do formato textual legado produzido por AcervoService::extrairZip(). */
final class RegrasPacotes
{
    private const MARCADOR = '/^=== ([^\r\n]+\.pdf) ===[ \t]*\r?$/mi';

    public static function ehPacote(string $nomeArquivo, ?string $texto): bool
    {
        return preg_match('/\.zip$/i', $nomeArquivo) === 1
            || ($texto !== null && preg_match(self::MARCADOR, $texto) === 1);
    }

    /**
     * Separa sem misturar textos, inclusive quando os nomes internos se repetem.
     * A ordem identifica a ocorrência no texto legado, não a identidade física do PDF.
     * Texto vazio é preservado para revisão (ex.: PDF digitalizado).
     * @return list<array{ordem:int,nome:string,texto:string,sha256_texto:string}>
     */
    public static function desmembrar(string $texto): array
    {
        $texto = str_replace(["\r\n", "\r"], "\n", $texto);
        $n = preg_match_all(self::MARCADOR, $texto, $m, PREG_OFFSET_CAPTURE);
        if (!$n || trim(substr($texto, 0, $m[0][0][1])) !== '') {
            throw new \InvalidArgumentException('pacote sem marcadores válidos ou com texto antes do primeiro PDF');
        }
        $r = [];
        foreach ($m[0] as $i => [$marcador, $pos]) {
            $inicio = $pos + strlen($marcador);
            $fim = $m[0][$i + 1][1] ?? strlen($texto);
            $corpo = trim(substr($texto, $inicio, $fim - $inicio));
            $r[] = ['ordem' => $i + 1, 'nome' => $m[1][$i][0], 'texto' => $corpo,
                'sha256_texto' => hash('sha256', $corpo)];
        }
        return $r;
    }
}
