<?php
declare(strict_types=1);

namespace DizTudo\Infra\Download;

/**
 * Downloads em paralelo (curl_multi), com limite de conexões por site: servidores de arquivos (CDN, S3) aceitam várias ao
 * mesmo tempo; nos sites das bancas, no máximo duas, com uma pausa curta entre os grupos.
 */
final class Baixador
{
    public const AGENTE = 'DizTudo/1.0 (estudo pessoal; kovags.com)';
    /** Servidores de arquivos: sem pausa e com até $simultaneos conexões. */
    private const CDN = '/(^|\.)(cdn\.cebraspe\.org\.br|amazonaws\.com|anexos(-r2|\.cdn)\.selecao\.net\.br|arquivos-site\.institutoaocp\.org\.br|arquivos\d*\.ibgpconcursos\.com\.br)$/i';

    public static function ehCdn(string $url): bool
    {
        return (bool)preg_match(self::CDN, (string)parse_url($url, PHP_URL_HOST));
    }

    /**
     * @param array<string, array{url:string, seguir?:bool, max?:int}> $pedidos chave => pedido (seguir: aceita redirecionamento)
     * @return array<string, string|\RuntimeException> chave => conteúdo, ou o erro
     */
    public static function varios(array $pedidos, int $simultaneos = 6): array
    {
        $r = [];
        // grupos por site: CDN até $simultaneos de uma vez; sites das bancas, de dois em dois
        $porHost = [];
        foreach ($pedidos as $k => $p) $porHost[(string)parse_url($p['url'], PHP_URL_HOST)][$k] = $p;
        $grupos = [];
        foreach ($porHost as $host => $lista) {
            $cdn = self::ehCdn('https://' . $host . '/');
            foreach (array_chunk($lista, $cdn ? max(1, $simultaneos) : 2, true) as $g) $grupos[] = [$g, $cdn];
        }
        foreach ($grupos as [$grupo, $cdn]) {
            $mh = curl_multi_init();
            $hs = [];
            $bufs = [];
            foreach ($grupo as $k => $p) {
                $max = $p['max'] ?? 150_000_000;
                $bufs[$k] = '';
                $ch = curl_init($p['url']);
                $buf = &$bufs[$k];
                curl_setopt_array($ch, [CURLOPT_TIMEOUT => 240, CURLOPT_USERAGENT => self::AGENTE,
                    CURLOPT_HTTPHEADER => ['Accept: application/pdf, application/zip, */*'],
                    CURLOPT_FOLLOWLOCATION => !empty($p['seguir']), CURLOPT_MAXREDIRS => 2, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
                    CURLOPT_WRITEFUNCTION => function ($ch, $d) use (&$buf, $max) { $buf .= $d; return strlen($buf) > $max ? 0 : strlen($d); }]);
                unset($buf);
                $hs[$k] = $ch;
                curl_multi_add_handle($mh, $ch);
            }
            do {
                $st = curl_multi_exec($mh, $ativos);
                if ($ativos) curl_multi_select($mh, 1.0);
            } while ($ativos && $st === CURLM_OK);
            foreach ($hs as $k => $ch) {
                $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                $r[$k] = $status === 200 ? $bufs[$k] : new \RuntimeException($status === 0 ? 'sem resposta: ' . curl_error($ch) : "download falhou ($status)");
                curl_multi_remove_handle($mh, $ch);
                curl_close($ch);
            }
            curl_multi_close($mh);
            if (!$cdn) usleep(300_000);   // gentil com o site da banca
        }
        return $r;
    }
}
