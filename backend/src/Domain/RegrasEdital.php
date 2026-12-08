<?php
declare(strict_types=1);

namespace DizTudo\Domain;

/**
 * Estrutura de um cargo de um edital (blocos de conhecimento, disciplinas, questões e tópicos), como a interface a
 * extrai com a IA: confere a forma e os limites, reconhece a disciplina pelo nome e agrupa por bloco.
 */
final class RegrasEdital
{
    public const MAX_DISCIPLINAS = 60;
    public const MAX_TOPICOS = 500;   // editais de carreiras jurídicas passam de 400 tópicos numa disciplina
    public const MAX_TEXTO = 300;

    /** Chave do cargo para reaproveitar a estrutura: sem acentos, minúsculas, sem pontuação. */
    public static function chaveCargo(string $cargo): string
    {
        return mb_substr(RegrasQuestoes::dobrarTexto($cargo), 0, 200);
    }

    /**
     * Confere e normaliza a estrutura recebida: {"cargo", "disciplinas":[{"nome","bloco","nomeBloco","questoes","topicos"}]}.
     * @param array<string, array{nome:string, apelidos:list<string>}> $disciplinas taxonomia para reconhecer os nomes
     * @return array{cargo:string, blocos:list<array{bloco:?string, nome_original:?string, questoes:?int, conteudos:list<array{disciplina:?string, nome_original:string, questoes:?int, topicos:list<string>}>}>}
     */
    public static function estrutura(mixed $dados, array $disciplinas): array
    {
        if (!is_array($dados)) throw new ErroValidacao('Estrutura do edital inválida.');
        $cargo = trim(mb_substr((string)($dados['cargo'] ?? ''), 0, 200));
        if ($cargo === '') throw new ErroValidacao('Informe o cargo.');
        $lista = $dados['disciplinas'] ?? null;
        if (!is_array($lista) || !$lista) throw new ErroValidacao('Edital sem disciplinas.');
        if (count($lista) > self::MAX_DISCIPLINAS) throw new ErroValidacao('Edital com disciplinas demais.');
        $blocos = [];
        foreach (array_values($lista) as $d) {
            if (!is_array($d)) continue;
            $nome = trim(mb_substr((string)($d['nome'] ?? ''), 0, self::MAX_TEXTO));
            if ($nome === '') continue;
            $bloco = in_array($d['bloco'] ?? null, RegrasQuestoes::BLOCOS, true) ? $d['bloco']
                : (RegrasQuestoes::blocoDoNome(preg_replace('/^\s*conhecimentos\s+/iu', '', (string)($d['nomeBloco'] ?? ''))) ?? null);
            $nomeBloco = trim(mb_substr((string)($d['nomeBloco'] ?? ''), 0, self::MAX_TEXTO)) ?: null;
            $topicos = [];
            $mapa = [];   // posição do tópico (1, 2...) => [[disciplina, assunto|null], ...] (estruturas prontas, migração 048)
            foreach (array_slice(is_array($d['topicos'] ?? null) ? $d['topicos'] : [], 0, self::MAX_TOPICOS) as $t) {
                $ligados = is_array($t) && is_array($t['assuntos'] ?? null) ? $t['assuntos'] : [];
                $t = trim(mb_substr((string)(is_array($t) ? ($t['texto'] ?? '') : $t), 0, self::MAX_TEXTO));
                if ($t === '') continue;
                $topicos[] = $t;
                foreach (array_slice($ligados, 0, 5) as $l) {
                    $dl = is_array($l) ? (string)($l['disciplina'] ?? '') : '';
                    if ($dl !== '' && isset($disciplinas[$dl])) $mapa[count($topicos)][] = [$dl, is_string($l['assunto'] ?? null) && $l['assunto'] !== '' ? $l['assunto'] : null];
                }
            }
            $codigo = is_string($d['disciplina'] ?? null) && isset($disciplinas[$d['disciplina']]) ? $d['disciplina'] : null;
            $q = (int)($d['questoes'] ?? 0);
            $chave = ($bloco ?? '') . '|' . ($nomeBloco ?? '');
            $blocos[$chave] ??= ['bloco' => $bloco, 'nome_original' => $nomeBloco, 'questoes' => null, 'conteudos' => []];
            $blocos[$chave]['conteudos'][] = ['disciplina' => $codigo ?? self::reconhecer($nome, $disciplinas), 'nome_original' => $nome,
                'questoes' => $q > 0 && $q <= 300 ? $q : null, 'topicos' => $topicos] + ($mapa ? ['mapa' => $mapa] : []);
        }
        if (!$blocos) throw new ErroValidacao('Edital sem disciplinas.');
        foreach ($blocos as &$b) {
            $soma = array_sum(array_map(fn($c) => (int)$c['questoes'], $b['conteudos']));
            $b['questoes'] = $soma > 0 ? $soma : null;
        }
        unset($b);
        return ['cargo' => $cargo, 'blocos' => array_values($blocos)];
    }

    /**
     * Código da disciplina pelo nome do edital: igual ao nome ou a um apelido, ou contendo um deles como palavras
     * inteiras (o mais longo vence: "Direito Processual Civil" é pcv, não civ). Sem correspondência: null.
     * @param array<string, array{nome:string, apelidos:list<string>}> $disciplinas
     */
    public static function reconhecer(string $nome, array $disciplinas): ?string
    {
        $n = ' ' . RegrasQuestoes::dobrarTexto($nome) . ' ';
        foreach ($disciplinas as $codigo => $d) {
            if (RegrasQuestoes::dobrarTexto($d['nome']) === trim($n)) return (string)$codigo;
        }
        $melhor = null;
        $tamanho = 0;
        foreach ($disciplinas as $codigo => $d) {
            foreach (array_merge([$d['nome']], $d['apelidos']) as $termo) {
                $t = RegrasQuestoes::dobrarTexto($termo);
                if ($t === '') continue;
                if (trim($n) === $t) return (string)$codigo;
                if (str_contains($n, " $t ") && mb_strlen($t) > $tamanho) { $melhor = (string)$codigo; $tamanho = mb_strlen($t); }
            }
        }
        return $melhor;
    }

    /** Estrutura gravada → formato da interface (o mesmo da extração com IA). */
    public static function paraInterface(string $cargo, array $blocos): array
    {
        $disc = [];
        foreach ($blocos as $b) foreach ($b['conteudos'] as $c) {
            $disc[] = ['nome' => $c['nome_original'], 'disciplina' => $c['disciplina'], 'bloco' => $b['bloco'], 'nomeBloco' => $b['nome_original'],
                'questoes' => $c['questoes'] ?? 0, 'topicos' => $c['topicos']];
        }
        return ['cargo' => $cargo, 'disciplinas' => $disc];
    }

    public const MAX_CARGOS = 150;   // editais da saúde passam de 70 cargos (SES-TO 2023: 72)

    /** Trecho do edital para a IA: inteiro até 90 mil caracteres; senão o começo e o conteúdo programático (como a interface). */
    public static function trecho(string $txt): string
    {
        if (mb_strlen($txt) <= 90000) return $txt;
        $ini = -1;
        $primeiro = -1;
        if (preg_match_all('/(anexo[^\n]{0,40}conte[úu]do|conte[úu]dos?\s+program[áa]tic|objetos?\s+de\s+avalia[çc][ãa]o)/iu', $txt, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[0] as [$t, $pos]) {
                if ($primeiro < 0) $primeiro = $pos;
                if ($pos > strlen($txt) * 0.25) { $ini = $pos; break; }
            }
        }
        if ($ini < 0) $ini = max(0, $primeiro);
        return mb_strcut($txt, 0, 6000) . "\n[…]\n" . mb_strcut($txt, $ini, 240000);
    }

    /** Pedido à IA com todos os cargos do edital; as disciplinas iguais para todos vêm uma vez só, em "comuns". */
    public static function promptTodos(string $trecho): string
    {
        return 'Extraia a estrutura deste edital de concurso público brasileiro, com TODOS os cargos que têm prova objetiva. '
            . 'Responda SOMENTE com JSON válido: {"dataProva":"AAAA-MM-DD ou vazio","comuns":[DISCIPLINA],'
            . '"cargos":[{"cargo":"","disciplinas":[DISCIPLINA]}]}, em que DISCIPLINA = {"nome":"","bloco":"basicos|especificos|especializados|complementares",'
            . '"nomeBloco":"","questoes":0,"topicos":[""]}. Ponha em "comuns" as disciplinas cobradas igualmente de todos os cargos '
            . '(com os mesmos tópicos) e, em cada cargo, só as dele. Use o nome do cargo como está no edital (com a área ou especialidade). '
            . 'Use os tópicos do conteúdo programático, curtos e sem numeração. Em "bloco", diga se a disciplina está nos conhecimentos '
            . 'básicos (também chamados gerais ou comuns), específicos, especializados ou complementares, e em "nomeBloco" o nome do bloco '
            . 'como está no edital; se o edital não separar blocos, deixe os dois vazios. Em "questoes", o número de questões da disciplina '
            . 'na prova objetiva, se o edital informar. Se o texto não for um edital com conteúdo programático, responda {"cargos":[]}. '
            . "Texto do edital:\n\n" . $trecho;
    }

    /**
     * Resposta da IA (promptTodos) → estrutura de cada cargo (comuns + as do cargo), já conferida por estrutura().
     * Cargos repetidos (mesma chave) ficam com a primeira ocorrência.
     * @return array{data_prova:?string, cargos:list<array{cargo:string, blocos:list<array>}>}
     */
    public static function lerTodos(mixed $j, array $disciplinas): array
    {
        if (!is_array($j)) throw new ErroValidacao('Resposta da IA sem JSON.');
        $data = is_string($j['dataProva'] ?? null) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $j['dataProva'], $dm)
            && checkdate((int)$dm[2], (int)$dm[3], (int)$dm[1]) ? $j['dataProva'] : null;
        $comuns = is_array($j['comuns'] ?? null) ? array_values(array_filter($j['comuns'], 'is_array')) : [];
        $cargos = [];
        foreach (array_slice(is_array($j['cargos'] ?? null) ? $j['cargos'] : [], 0, self::MAX_CARGOS) as $c) {
            if (!is_array($c)) continue;
            $nome = trim(mb_substr((string)($c['cargo'] ?? ''), 0, 200));
            $chave = self::chaveCargo($nome);
            if ($nome === '' || isset($cargos[$chave])) continue;
            $proprias = is_array($c['disciplinas'] ?? null) ? array_values(array_filter($c['disciplinas'], 'is_array')) : [];
            $todas = array_slice(array_merge($comuns, $proprias), 0, self::MAX_DISCIPLINAS);
            if (!$todas) continue;
            try {
                $cargos[$chave] = self::estrutura(['cargo' => $nome, 'disciplinas' => $todas], $disciplinas);
            } catch (ErroValidacao) {
                continue;
            }
        }
        return ['data_prova' => $data, 'cargos' => array_values($cargos)];
    }

    /**
     * Assunto da taxonomia para um tópico do edital: compara os radicais (sem "s" final, até 6 letras, sem palavras
     * vazias) do nome do assunto com os do tópico; nota = parte do nome do assunto presente no tópico, mínimo 2/3; o
     * maior vence (empate: o nome mais longo). Número de lei presente nos dois ("8.112/1990") vale nota cheia.
     * @param array<string,string> $assuntos código => nome (da disciplina do tópico)
     */
    private const MESES = ['JANEIRO' => 1, 'FEVEREIRO' => 2, 'MARÇO' => 3, 'MARCO' => 3, 'ABRIL' => 4, 'MAIO' => 5, 'JUNHO' => 6,
        'JULHO' => 7, 'AGOSTO' => 8, 'SETEMBRO' => 9, 'OUTUBRO' => 10, 'NOVEMBRO' => 11, 'DEZEMBRO' => 12];

    /**
     * Data de aplicação das provas objetivas lida no texto do edital, sem IA: a linha do cronograma ("Aplicação das provas
     * objetivas 12/9/2021", "13 e 14/7/2021") ou a frase ("as provas objetivas serão aplicadas na data provável de 12 de
     * setembro de 2021"). Vale a última menção do texto (o cronograma fica no fim do edital de abertura; numa retificação, o
     * "leia-se" vem depois do "onde se lê"). Numa mudança de data ("de 12 de setembro para 19 de setembro"), vale a nova.
     * Menções que tratam de outra etapa (prática, oral, TAF, títulos, curso de formação) são ignoradas, e o ano tem de estar
     * perto do ano do concurso, quando informado.
     */
    public static function dataProvaCronograma(string $texto, ?int $anoConcurso = null): ?string
    {
        $t = (string)preg_replace('/\s+/u', ' ', mb_strtoupper($texto));
        $mes = implode('|', array_keys(self::MESES));
        $data = '(?:(\d{1,2})[º°]?(?:\s*(?:,|E|A)\s*\d{1,2}[º°]?)*\s*\/\s*(\d{1,2})\s*\/\s*(\d{4}|\d{2})(?!\d)'
            . "|(\d{1,2})[º°]?\s+DE\s+($mes)(?:\s+DE\s+(\d{4}))?)";
        if (!preg_match_all('/(?:APLICA[ÇC][ÃA]O|REALIZA[ÇC][ÃA]O) D[AO]S? PROVAS?|PROVAS? OBJETIVAS?[^.;]{0,80}?SER[ÃA]O (?:RE)?(?:APLICADAS?|REALIZADAS?)/u',
            $t, $ancoras, PREG_OFFSET_CAPTURE)) return null;
        $achada = null;
        foreach ($ancoras[0] as [$ancora, $pos]) {
            $janela = substr($t, $pos + strlen($ancora), 400);
            if (!preg_match_all("/$data/u", $janela, $ds, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) continue;
            $antes = substr($janela, 0, $ds[0][0][1]);
            if (mb_strlen($antes) > 160) continue;
            $objetiva = str_contains($ancora . $antes, 'OBJETIV');
            if (!$objetiva && preg_match('/PR[ÁA]TICA|ORAL|DISCURSIVA|APTID|\bTAF\b|T[ÍI]TULOS|FORMA[ÇC][ÃA]O|ETAPA|F[ÍI]SIC|PER[ÍI]CIA/u', $antes)) continue;
            $escolhida = $ds[0];
            if (isset($ds[1])) {
                $entre = substr($janela, $ds[0][0][1] + strlen($ds[0][0][0]), $ds[1][0][1] - $ds[0][0][1] - strlen($ds[0][0][0]));
                if (mb_strlen($entre) < 60 && preg_match('/\bPARA\b|LEIA-SE/u', $entre)) $escolhida = $ds[1];
            }
            $d = self::dataDoTrecho($escolhida, $ds[1] ?? null, $anoConcurso);
            if ($d !== null) $achada = $d;
        }
        return $achada;
    }

    /** @param array<int, array{0:string,1:int}> $m grupos de uma data (numérica: 1-3; por extenso: 4-6) */
    private static function dataDoTrecho(array $m, ?array $seguinte, ?int $anoConcurso): ?string
    {
        if (($m[1][0] ?? '') !== '') {
            [$dia, $mes, $ano] = [(int)$m[1][0], (int)$m[2][0], (int)$m[3][0]];
        } else {
            [$dia, $mes] = [(int)$m[4][0], self::MESES[$m[5][0]] ?? 0];
            $ano = (int)($m[6][0] ?? 0);
            if (!$ano && $seguinte !== null) $ano = (int)($seguinte[6][0] ?? ($seguinte[3][0] ?? 0));
            if (!$ano && $anoConcurso !== null) $ano = $anoConcurso;
        }
        if ($ano > 0 && $ano < 100) $ano += 2000;
        if (!$ano || !checkdate($mes, $dia, $ano) || $ano < 1990) return null;
        if ($anoConcurso !== null && ($ano < $anoConcurso - 1 || $ano > $anoConcurso + 2)) return null;
        return sprintf('%04d-%02d-%02d', $ano, $mes, $dia);
    }

    public static function assuntoDoTopico(string $topico, array $assuntos): ?string
    {
        $t = self::radicais($topico);
        if (!$t) return null;
        $melhor = null;
        $nota = 0.0;
        $tam = 0;
        foreach ($assuntos as $codigo => $nome) {
            $a = self::radicais($nome);
            if (!$a) continue;
            $leis = array_filter($a, fn($r) => str_starts_with($r, 'lei:'));
            $n = $leis && array_intersect($leis, $t) ? 1.0 : count(array_intersect($a, $t)) / count($a);
            if ($n > $nota + 1e-9 || (abs($n - $nota) < 1e-9 && count($a) > $tam)) { $melhor = (string)$codigo; $nota = $n; $tam = count($a); }
        }
        return $nota >= 0.66 ? $melhor : null;
    }

    /** @return list<string> */
    private static function radicais(string $texto): array
    {
        $leis = [];
        if (preg_match_all('/\b(\d{1,2})\.?(\d{3})\s*\/\s*\d{2,4}/u', $texto, $m, PREG_SET_ORDER)) foreach ($m as $x) $leis[] = 'lei:' . $x[1] . $x[2];
        $vazias = ['de', 'da', 'do', 'das', 'dos', 'e', 'a', 'o', 'as', 'os', 'em', 'no', 'na', 'nos', 'nas', 'por', 'para', 'com', 'lei',
            'art', 'arts', 'seu', 'sua', 'suas', 'seus', 'ao', 'aos', 'um', 'uma', 'nocoes', 'nocao', 'geral', 'gerais', 'conceito', 'conceitos'];
        $r = [];
        foreach (explode(' ', RegrasQuestoes::dobrarTexto($texto)) as $w) {
            if ($w === '' || ctype_digit($w) || in_array($w, $vazias, true) || mb_strlen($w) < 3) continue;
            $r[] = mb_substr(rtrim($w, 's') ?: $w, 0, 6);
        }
        return array_values(array_unique(array_merge($r, $leis)));
    }
}
