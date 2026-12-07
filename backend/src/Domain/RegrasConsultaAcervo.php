<?php
declare(strict_types=1);

namespace DizTudo\Domain;

/**
 * Regras da consulta ao acervo pela interface: dois modos de busca.
 *  - abertos: concursos com prova ainda não aplicada (fase aberta no site da banca, ou edital de abertura publicado e
 *    nenhum caderno de prova ainda). O plano usa a data da prova.
 *  - realizados: concursos que já têm caderno de prova; filtráveis por banca, órgão e cargo. O prazo de estudo é
 *    escolhido pelo candidato, que mira aquele concurso mesmo sem edital aberto.
 */
final class RegrasConsultaAcervo
{
    public const SITUACOES = ['abertos', 'realizados'];
    public const FASES_ABERTAS = ['inscricoes-abertas', 'em-andamento', 'novos', 'Inscrições abertas', 'Em andamento', 'Previsto'];
    public const POR_PAGINA = 30;
    /** Tipos de arquivo cujo texto a interface pode pedir (para extrair o conteúdo programático). */
    public const TIPOS_TEXTO = ['edital_abertura', 'edital_retificacao'];
    public const MAX_TEXTO = 400_000;

    /**
     * Valida e normaliza os filtros vindos da URL.
     * @return array{situacao:string, banca:?string, orgao:string, cargo:string, pagina:int}
     */
    public static function filtros(array $q): array
    {
        $situacao = (string)($q['situacao'] ?? 'abertos');
        if (!in_array($situacao, self::SITUACOES, true)) throw new ErroValidacao('Situação deve ser "abertos" ou "realizados".');
        $banca = trim((string)($q['banca'] ?? ''));
        if ($banca !== '' && !in_array($banca, RegrasAcervo::BANCAS, true)) throw new ErroValidacao('Banca desconhecida.');
        $texto = function (string $k) use ($q): string {
            $v = trim((string)preg_replace('/\s+/u', ' ', (string)($q[$k] ?? '')));
            if (mb_strlen($v) > 80) throw new ErroValidacao("O filtro \"$k\" passa de 80 caracteres.");
            return $v;
        };
        $pagina = max(1, min(200, (int)($q['pagina'] ?? 1)));
        return ['situacao' => $situacao, 'banca' => $banca ?: null, 'orgao' => $texto('orgao'), 'cargo' => $texto('cargo'), 'pagina' => $pagina];
    }

    public const PERIODOS = [1, 2, 3, 5, 10];

    /**
     * Filtros da incidência: banca (obrigatória), período em anos (vazio = todo o acervo) e disciplina (código).
     * @return array{banca:string, desde:?int, anos:?int, disciplina:?string, bloco:?string}
     */
    public static function filtrosIncidencia(array $q, int $anoAtual): array
    {
        $banca = (string)($q['banca'] ?? '');
        if (!in_array($banca, RegrasAcervo::BANCAS, true)) throw new ErroValidacao('Escolha uma banca.');
        $anos = (string)($q['anos'] ?? '');
        if ($anos !== '' && !in_array((int)$anos, self::PERIODOS, true)) throw new ErroValidacao('Período deve ser 1, 2, 3, 5 ou 10 anos.');
        $disc = (string)($q['disciplina'] ?? '');
        if ($disc !== '' && !isset(RegrasQuestoes::disciplinas()[$disc])) throw new ErroValidacao('Disciplina desconhecida.');
        $bloco = (string)($q['bloco'] ?? '');
        if ($bloco !== '' && !in_array($bloco, RegrasQuestoes::BLOCOS, true)) throw new ErroValidacao('Bloco deve ser basicos, especificos, especializados ou complementares.');
        // "últimos N anos" = o ano atual e os N - 1 anteriores (o acervo guarda o ano do concurso, não o mês)
        return ['banca' => $banca, 'anos' => $anos === '' ? null : (int)$anos, 'desde' => $anos === '' ? null : $anoAtual - (int)$anos + 1,
            'disciplina' => $disc === '' ? null : $disc, 'bloco' => $bloco === '' ? null : $bloco];
    }

    public const RESUMOS = ['orgaos', 'cargos', 'editais'];

    /**
     * Filtros das views de resumo (GET /acervo/resumo/{tipo}): tipo, banca opcional, e um de: órgão (id), cargo (chave)
     * ou disciplina (nos editais); sem ele, a resposta lista os órgãos ou cargos (com busca) ou as disciplinas.
     * @return array{tipo:string, banca:?string, orgao:?int, cargo:?string, disciplina:?string, busca:?string}
     */
    public static function filtrosResumo(string $tipo, array $q): array
    {
        if (!in_array($tipo, self::RESUMOS, true)) throw new ErroValidacao('Resumo deve ser orgaos, cargos ou editais.');
        $banca = (string)($q['banca'] ?? '');
        if ($banca !== '' && !in_array($banca, RegrasAcervo::BANCAS, true)) throw new ErroValidacao('Banca desconhecida.');
        $orgao = (string)($q['orgao'] ?? '');
        if ($orgao !== '' && !ctype_digit($orgao)) throw new ErroValidacao('Órgão inválido.');
        $cargo = trim((string)($q['cargo'] ?? ''));
        if (mb_strlen($cargo) > 200) throw new ErroValidacao('Cargo longo demais.');
        $disc = (string)($q['disciplina'] ?? '');
        if ($disc !== '' && !preg_match('/^[a-z0-9_]{1,40}$/', $disc)) throw new ErroValidacao('Disciplina inválida.');
        $busca = trim((string)($q['busca'] ?? ''));
        return ['tipo' => $tipo, 'banca' => $banca === '' ? null : $banca,
            'orgao' => $tipo === 'orgaos' && $orgao !== '' ? (int)$orgao : null,
            'cargo' => $tipo === 'cargos' && $cargo !== '' ? $cargo : null,
            'disciplina' => $disc === '' ? null : $disc,
            'busca' => $busca === '' ? null : mb_substr($busca, 0, 80)];
    }

    public const CRITERIOS = ['recorrentes', 'assuntos'];

    /**
     * Filtros do caderno de questões reais: banca, disciplina (com assuntos), assunto opcional, período, quantidade
     * (5 a 60) e critério ("recorrentes" ou "assuntos").
     * @return array{banca:string, disciplina:string, assunto:?string, desde:?int, n:int, criterio:string}
     */
    public static function filtrosCaderno(array $q, int $anoAtual): array
    {
        $base = self::filtrosIncidencia($q, $anoAtual);
        if ($base['disciplina'] === null || !isset(RegrasQuestoes::assuntos()[$base['disciplina']])) {
            throw new ErroValidacao('Por enquanto o caderno funciona para Língua Portuguesa, Direito Constitucional e Direito Administrativo.');
        }
        $assunto = (string)($q['assunto'] ?? '');
        if ($assunto !== '' && !isset(RegrasQuestoes::assuntos()[$base['disciplina']][$assunto])) throw new ErroValidacao('Assunto desconhecido.');
        $criterio = (string)($q['criterio'] ?? 'assuntos');
        if (!in_array($criterio, self::CRITERIOS, true)) throw new ErroValidacao('Critério deve ser "recorrentes" ou "assuntos".');
        return ['banca' => $base['banca'], 'disciplina' => $base['disciplina'], 'assunto' => $assunto ?: null, 'desde' => $base['desde'],
            'n' => max(5, min(60, (int)($q['n'] ?? 10))), 'criterio' => $criterio];
    }

    /** Termo de busca sem acentos e em minúsculas, como a expressão SQL de dobra() faz com as colunas. */
    public static function dobrar(string $s): string
    {
        return strtr(mb_strtolower($s), ['á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i', 'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o',
            'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ç' => 'c', 'ñ' => 'n']);
    }

    /** Palavras do filtro (cada uma precisa aparecer), já dobradas e com os curingas do LIKE escapados. @return list<string> */
    public static function palavras(string $filtro): array
    {
        $r = [];
        foreach (preg_split('/\s+/u', self::dobrar($filtro), -1, PREG_SPLIT_NO_EMPTY) as $p) {
            if (mb_strlen($p) < 2) continue;
            $r[] = '%' . strtr($p, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';   // "!" é o escape do LIKE (a barra confunde o PDO)
        }
        return array_slice($r, 0, 6);
    }

    /** Cargos a partir das descrições dos cadernos de prova ("PROVA 3 - ENGENHEIRO CIVIL", "Tipo 1 – Analista"). @return list<string> */
    public static function cargos(?string $descricoes, int $max = 12): array
    {
        $r = [];
        foreach (explode(' || ', (string)$descricoes) as $d) {
            $d = (string)preg_replace('/[^\p{L}\p{N}\p{P}\p{Zs}]+/u', ' ', $d);   // caracteres corrompidos viram espaço
            $d = trim((string)preg_replace([
                '/^(cadernos?|provas?)( de (provas?|quest[õo]es)| aplicadas| objetivas?)?\s*[-–:]?\s*/iu',      // "Caderno de provas -", "Provas aplicadas –", "PROVA 3 -"
                '/^\d+\s*[-–:]\s*/u',
                '/^conhecimentos (b[áa]sicos|espec[íi]ficos|gerais)\s*[-–:]?\s*/iu',
                '/^cargos? [\d e,]+\s*[:–-]?\s*/iu',                                       // "cargo 2:", "cargos 1 e 4"
                '/\s*\(((super)?ampliada|braille|ledor)\)\s*$/iu',
                '/^tipo\s*\d+\s*[-–:]\s*/iu',
                '/\s*[-–]\s*tipo\s*\d+.*$/iu', '/\s+/u'], ['', '', '', '', '', '', '', ' '], $d));
            if ($d === '' || mb_strlen($d) > 140 || preg_match('/^(acesse|provas?|caderno)|^(objetivas?|discursivas?|aplicadas)$/iu', $d)) continue;
            $r[mb_strtolower($d)] ??= $d;
            if (count($r) >= $max) break;
        }
        return array_values($r);
    }
}
