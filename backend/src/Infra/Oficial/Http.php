<?php
declare(strict_types=1);

namespace DizTudo\Infra\Oficial;

/** Requisições dos clientes de sites oficiais: identificação própria, pausa entre pedidos e leitura tolerante do HTML. */
final class Http
{
    public const AGENTE = 'DizTudo/1.0 (estudo pessoal; kovags.com)';

    public static function get(string $url, string $site): string
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 40, CURLOPT_USERAGENT => self::AGENTE,
            CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3]);
        $corpo = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($status !== 200 || !is_string($corpo)) throw new \RuntimeException("$site respondeu $status em $url");
        usleep(700_000);   // gentil com o site
        return $corpo;
    }

    /** @return array{bytes:string, tipo:?string} */
    public static function baixar(string $url, int $maxBytes = 60_000_000): array
    {
        $ch = curl_init($url);
        $buf = '';
        curl_setopt_array($ch, [CURLOPT_TIMEOUT => 120, CURLOPT_USERAGENT => self::AGENTE, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 2,
            CURLOPT_WRITEFUNCTION => function ($ch, $d) use (&$buf, $maxBytes) { $buf .= $d; return strlen($buf) > $maxBytes ? 0 : strlen($d); }]);
        curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($status !== 200) throw new \RuntimeException("download falhou ($status)");
        usleep(700_000);
        return ['bytes' => $buf, 'tipo' => null];
    }

    public static function dom(string $html): \DOMDocument
    {
        if (!mb_check_encoding($html, 'UTF-8')) $html = mb_convert_encoding($html, 'UTF-8', 'ISO-8859-1');
        $html = mb_encode_numericentity($html, [0x80, 0x10FFFF, 0, 0x1FFFFF], 'UTF-8');
        $d = new \DOMDocument();
        libxml_use_internal_errors(true);
        $d->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();
        return $d;
    }

    public static function texto(\DOMNode $n): string
    {
        return trim((string)preg_replace('/\s+/u', ' ', $n->textContent));
    }
}
