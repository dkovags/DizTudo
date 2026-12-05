<?php
declare(strict_types=1);

namespace DizTudo\Domain;

/** Regras do acervo de provas: tipo de cada arquivo pela descrição oficial e endereço do arquivo no site da banca. */
final class RegrasAcervo
{
    public const TIPOS_EXTRAIR = ['prova_objetiva', 'gabarito_definitivo', 'gabarito_preliminar', 'edital_abertura', 'edital_retificacao', 'gabarito'];
    /** Editais que não interessam ao estudo e costumam trazer dados pessoais de candidatos: só ficam no catálogo. */
    public const TIPOS_SO_CATALOGO = ['edital_outro', 'prova_outro_tipo'];   // outros tipos (2, 3, 4...) da FGV repetem a prova do tipo 1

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

    public static function statusInicial(string $tipo, string $nomeArquivo = 'a.pdf'): array
    {
        if (!preg_match('/\.pdf$/i', $nomeArquivo)) return ['status' => 'ignorado', 'pdf_status' => 'ignorado'];   // vídeos e outros formatos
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

    /** Só aceita baixar dos domínios oficiais de arquivos das bancas. */
    public static function urlPermitida(string $url): bool
    {
        $u = parse_url($url);
        if (($u['scheme'] ?? '') !== 'https') return false;
        return ($u['host'] ?? '') === 'cdn.cebraspe.org.br'
            || (($u['host'] ?? '') === 'conhecimento.fgv.br' && str_starts_with($u['path'] ?? '', '/sites/default/files/'))
            || (($u['host'] ?? '') === 'www.estudegratis.com.br' && str_starts_with($u['path'] ?? '', '/images/provas/'));
    }

    /** Tipo de um PDF do portal da FGV, pelo texto do link e pelo parágrafo em que ele aparece. */
    public static function tipoFgv(string $rotulo, string $contexto): string
    {
        $r = mb_strtoupper($rotulo);
        $c = mb_strtoupper($contexto);
        $tudo = $c . ' ' . $r;
        if (preg_match('/^TIPO\s*(\d+)/u', $r, $m)) {
            if (str_contains($c, 'DISCURSIVA')) return 'discursiva';
            return (int)$m[1] === 1 ? 'prova_objetiva' : 'prova_outro_tipo';
        }
        if (str_contains($tudo, 'GABARITO')) return str_contains($tudo, 'DEFINITIV') ? 'gabarito_definitivo' : 'gabarito_preliminar';
        if (preg_match('/ESPELHO|PADR[ÃA]O DE RESPOSTA/u', $tudo)) return 'padrao_resposta';
        if (preg_match('/RESULTADO|LISTAGEM|CONVOCA|RELA[ÇC][ÃA]O|HOMOLOGA|CLASSIFICA|APROVADOS|INSCRI|LOCAL DE PROVA/u', $tudo)) return 'edital_outro';
        if (preg_match('/^(RETIFICA|ERRATA)/u', $r)) return 'edital_retificacao';
        if (preg_match('/^EDITAL\b/u', $r)) return 'edital_abertura';
        if (preg_match('/^PROVA (OBJETIVA|DISCURSIVA)/u', $r)) return str_contains($r, 'DISCURSIVA') ? 'discursiva' : 'prova_objetiva';
        return 'edital_outro';
    }

    /** Tipo de um PDF do agregador pelo nome do arquivo (prova-..., gabarito-..., edital-... ou ...-prova.pdf). */
    public static function tipoAgregador(string $nome): string
    {
        $n = strtolower($nome);
        if (preg_match('/(^|-)gabarito(-|\.pdf$)/', $n)) return 'gabarito';
        if (preg_match('/(^|-)edital(-|\.pdf$)/', $n)) return 'edital_abertura';
        if (preg_match('/(^|-)prova(-|\.pdf$)/', $n)) return 'prova_objetiva';
        return 'outro';
    }

    /** Ano do concurso pelo código da FGV (tjrn2023 → 2023, macae24 → 2024). */
    public static function anoFgv(string $codigo): ?int
    {
        if (preg_match('/(20\d{2})(?!\d)/', $codigo, $m)) return (int)$m[1];
        if (preg_match('/(?<!\d)(1[5-9]|2\d)$/', $codigo, $m)) return 2000 + (int)$m[1];
        return null;
    }
}
