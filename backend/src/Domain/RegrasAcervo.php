<?php
declare(strict_types=1);

namespace DizTudo\Domain;

/** Regras do acervo de provas: tipo de cada arquivo pela descrição oficial e endereço do arquivo no site da banca. */
final class RegrasAcervo
{
    public const TIPOS_EXTRAIR = ['prova_objetiva', 'gabarito_definitivo', 'gabarito_preliminar', 'edital_abertura', 'edital_retificacao'];
    /** Editais que não interessam ao estudo e costumam trazer dados pessoais de candidatos: só ficam no catálogo. */
    public const TIPOS_SO_CATALOGO = ['edital_outro'];

    public static function tipo(string $descricao): string
    {
        $d = mb_strtoupper($descricao);
        if (str_contains($d, 'PADRÃO') || str_contains($d, 'PADRAO')) return 'padrao_resposta';
        if (str_contains($d, 'GABARITO')) {
            if (str_contains($d, 'DEFINITIV')) return 'gabarito_definitivo';
            return 'gabarito_preliminar';
        }
        if (preg_match('/DISCURSIVA|REDA[ÇC][ÃA]O|PE[ÇC]A PR[ÁA]TICA|ESTUDO DE CASO/u', $d)) return 'discursiva';
        if (preg_match('/\bPROVA\b|CADERNO/u', $d)) return 'prova_objetiva';
        return 'outro';
    }

    /** Tipo de um arquivo da lista de editais do concurso. */
    public static function tipoEdital(string $descricao): string
    {
        $d = mb_strtoupper($descricao);
        if (preg_match('/REABERTURA|COMUNICADO/u', $d) || !preg_match('/\bABERTURA\b/u', $d)) return 'edital_outro';
        return preg_match('/RETIFICA/u', $d) ? 'edital_retificacao' : 'edital_abertura';
    }

    public static function statusInicial(string $tipo): array
    {
        return [
            'status' => in_array($tipo, self::TIPOS_EXTRAIR, true) ? 'pendente' : 'ignorado',
            'pdf_status' => in_array($tipo, self::TIPOS_SO_CATALOGO, true) ? 'ignorado' : 'pendente',
        ];
    }

    public static function url(string $codigo, string $nomeArquivo): string
    {
        return 'https://cdn.cebraspe.org.br/concursos/' . rawurlencode($codigo) . '/arquivos/' . rawurlencode($nomeArquivo);
    }

    /** "19/02/2024 15:10" → "2024-02-19 15:10:00" (horário de Brasília) ou null. */
    public static function data(?string $s): ?string
    {
        if (!$s || !preg_match('#^(\d{2})/(\d{2})/(\d{4})(?: (\d{2}):(\d{2}))?$#', trim($s), $m)) return null;
        return sprintf('%s-%s-%s %s:%s:00-03', $m[3], $m[2], $m[1], $m[4] ?? '00', $m[5] ?? '00');
    }

    /** Só aceita baixar do domínio oficial de arquivos da banca. */
    public static function urlPermitida(string $url): bool
    {
        $u = parse_url($url);
        return ($u['scheme'] ?? '') === 'https' && ($u['host'] ?? '') === 'cdn.cebraspe.org.br';
    }
}
