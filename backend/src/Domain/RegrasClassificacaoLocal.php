<?php
declare(strict_types=1);

namespace DizTudo\Domain;

/**
 * Classificação de questões sem IA, pela própria taxonomia (PD0021): compara o texto da questão com o vocabulário de
 * cada folha (nome da folha e do pai, tópicos de edital ligados a ela e questões já classificadas) e devolve a folha
 * mais provável com uma nota de confiança. O que ficar duvidoso vai para a IA.
 *
 * Regras puras: o índice é montado a partir de listas (TaxonomiaRepository::vocabulario) e não acessa o banco.
 */
final class RegrasClassificacaoLocal
{
    /** Palavras comuns que não ajudam a distinguir assuntos (já dobradas, sem acento). */
    private const VAZIAS = ['a', 'o', 'e', 'as', 'os', 'um', 'uma', 'uns', 'umas', 'de', 'da', 'do', 'das', 'dos', 'em', 'na', 'no', 'nas', 'nos',
        'por', 'pela', 'pelo', 'pelas', 'pelos', 'para', 'com', 'sem', 'sob', 'sobre', 'entre', 'ate', 'apos', 'ante', 'que', 'qual', 'quais',
        'se', 'ou', 'nao', 'sim', 'mais', 'menos', 'muito', 'muitos', 'muita', 'muitas', 'como', 'quando', 'onde', 'seu', 'sua', 'seus',
        'suas', 'ele', 'ela', 'eles', 'elas', 'isso', 'isto', 'esse', 'essa', 'esses', 'essas', 'este', 'esta', 'estes', 'estas', 'aquele',
        'aquela', 'ser', 'sao', 'foi', 'era', 'sera', 'ter', 'tem', 'tendo', 'ha', 'haver', 'pode', 'podem', 'deve', 'devem', 'cada', 'todo',
        'toda', 'todos', 'todas', 'outro', 'outra', 'outros', 'outras', 'mesmo', 'mesma', 'tambem', 'ja', 'ainda', 'apenas', 'so', 'bem',
        'assinale', 'alternativa', 'opcao', 'afirmativa', 'afirmativas', 'correta', 'correto', 'corretas', 'incorreta', 'incorreto', 'item',
        'itens', 'seguir', 'abaixo', 'acima', 'julgue', 'considerando', 'considere', 'acordo', 'relacao', 'respeito', 'caso', 'situacao',
        'hipotetica', 'texto', 'questao', 'exceto', 'verdadeira', 'falsa', 'avalie', 'analise', 'leia', 'observe', 'apresenta', 'indique',
        'certo', 'errado', 'tipo', 'pagina', 'prova', 'branca', 'nocoes', 'conceitos', 'conceito', 'aspectos', 'geral', 'gerais', 'basicos',
        'lei', 'artigo', 'art', 'paragrafo', 'inciso'];

    /** Pesos de cada fonte do vocabulário de uma folha. */
    private const PESO_NOME = 4.0;
    private const PESO_PAI = 1.5;
    private const PESO_TOPICO = 1.0;
    private const PESO_EXEMPLO = 2.0;

    /** Palavras de um texto, dobradas, sem as vazias e reduzidas a um radical simples (6 letras). @return list<string> */
    public static function termos(string $texto): array
    {
        $t = RegrasConsultaAcervo::dobrar($texto);
        $t = (string)preg_replace('/(\d)\.(\d)/', '$1$2', $t);   // 8.112 e 7.508 viram um número só
        preg_match_all('/[a-z0-9]+/', $t, $m);
        $r = [];
        foreach ($m[0] as $p) {
            if (ctype_digit($p)) { if (strlen($p) >= 3) $r[] = $p; continue; }
            if (strlen($p) < 3 || in_array($p, self::VAZIAS, true)) continue;
            $r[] = self::radical($p);
        }
        return $r;
    }

    /** Radical simples: tira plural e algumas terminações e corta em 6 letras. */
    public static function radical(string $p): string
    {
        foreach (['oes' => 'ao', 'aes' => 'ao', 'ais' => 'al', 'eis' => 'el', 'res' => 'r', 'zes' => 'z', 'ns' => 'm', 's' => ''] as $fim => $troca) {
            if (strlen($p) > 4 && str_ends_with($p, $fim)) { $p = substr($p, 0, -strlen($fim)) . $troca; break; }
        }
        return substr($p, 0, 6);
    }

    /**
     * Índice de busca: peso de cada termo em cada folha (tf-idf normalizado) e as folhas por termo.
     * @param list<array{disciplina:string, codigo:string, nome:string, pai:?string, elegivel:bool}> $assuntos assuntos ativos
     * @param list<array{texto:string, chaves:list<string>, ocorrencias?:int}> $topicos textos de tópicos de edital e as chaves 'disc:codigo'
     * @param list<array{texto:string, disciplina:string, assunto:?string}> $exemplos questões já classificadas
     * @return array{folhas:array<string,array{disciplina:string,codigo:string,nome:string}>, termos:array<string,array<string,float>>, disc:array<string,array<string,float>>}
     */
    public static function indice(array $assuntos, array $topicos = [], array $exemplos = []): array
    {
        $nomes = [];
        foreach ($assuntos as $a) $nomes[$a['disciplina'] . ':' . $a['codigo']] = $a['nome'];
        $tf = [];    // chave da folha => termo => peso
        $folhas = [];
        $soma = function (string $chave, string $texto, float $peso) use (&$tf) {
            foreach (array_count_values(self::termos($texto)) as $t => $n) $tf[$chave][$t] = ($tf[$chave][$t] ?? 0) + $peso * (1 + log($n));
        };
        foreach ($assuntos as $a) {
            if (!$a['elegivel']) continue;
            $k = $a['disciplina'] . ':' . $a['codigo'];
            $folhas[$k] = ['disciplina' => $a['disciplina'], 'codigo' => $a['codigo'], 'nome' => $a['nome']];
            $soma($k, $a['nome'], self::PESO_NOME);
            if (!empty($a['pai'])) $soma($k, $nomes[$a['disciplina'] . ':' . $a['pai']] ?? '', self::PESO_PAI);
        }
        // pai citado num tópico: o tópico vale para as folhas dele, com peso menor
        $filhas = [];
        foreach ($assuntos as $a) if ($a['elegivel'] && !empty($a['pai'])) $filhas[$a['disciplina'] . ':' . $a['pai']][] = $a['disciplina'] . ':' . $a['codigo'];
        foreach ($topicos as $tp) {
            $chaves = array_values(array_unique($tp['chaves']));
            foreach ($chaves as $c) {
                $alvos = isset($folhas[$c]) ? [$c => 1.0] : array_fill_keys($filhas[$c] ?? [], 0.3);
                $peso = self::PESO_TOPICO / max(1, count($chaves)) * (1 + log(1 + (int)($tp['ocorrencias'] ?? 1)) / 4);
                foreach ($alvos as $k => $fator) $soma($k, $tp['texto'], $peso * $fator);
            }
        }
        foreach ($exemplos as $e) {
            $k = $e['disciplina'] . ':' . ($e['assunto'] ?? '');
            if (isset($folhas[$k])) $soma($k, $e['texto'], self::PESO_EXEMPLO);
        }
        // idf pelas folhas e normalização de cada folha
        $df = [];
        foreach ($tf as $termos) foreach ($termos as $t => $_) $df[$t] = ($df[$t] ?? 0) + 1;
        $n = max(1, count($tf));
        $termos = [];
        $disc = [];
        foreach ($tf as $k => $ts) {
            $norma = 0.0;
            foreach ($ts as $t => $w) { $ts[$t] = $w * log(1 + $n / $df[$t]); $norma += $ts[$t] ** 2; }
            $norma = sqrt($norma) ?: 1.0;
            foreach ($ts as $t => $w) {
                $termos[$t][$k] = $w / $norma;
                $d = $folhas[$k]['disciplina'];
                $disc[$d][$t] = max($disc[$d][$t] ?? 0, $w / $norma);
            }
        }
        return ['folhas' => $folhas, 'termos' => $termos, 'disc' => $disc];
    }

    /**
     * Pontuação de uma questão em cada folha (soma dos pesos dos termos que ela tem, com idf da questão).
     * @param list<string>|null $disciplinas só estas disciplinas (null = todas)
     * @return array<string,float> chave da folha => nota, da maior para a menor
     */
    public static function pontuar(string $texto, array $indice, ?array $disciplinas = null): array
    {
        $r = [];
        $termos = array_count_values(self::termos($texto));
        foreach ($termos as $t => $n) {
            foreach ($indice['termos'][$t] ?? [] as $k => $w) {
                if ($disciplinas !== null && !in_array($indice['folhas'][$k]['disciplina'], $disciplinas, true)) continue;
                $r[$k] = ($r[$k] ?? 0) + $w * (1 + log($n));
            }
        }
        arsort($r);
        return $r;
    }

    /** Nota de cada disciplina: soma das 3 melhores folhas dela. @param array<string,float> $notas @return array<string,float> */
    public static function notasDisciplinas(array $notas, array $indice): array
    {
        $r = [];
        $usadas = [];
        foreach ($notas as $k => $v) {
            $d = $indice['folhas'][$k]['disciplina'];
            if (($usadas[$d] ?? 0) >= 3) continue;
            $usadas[$d] = ($usadas[$d] ?? 0) + 1;
            $r[$d] = ($r[$d] ?? 0) + $v;
        }
        arsort($r);
        return $r;
    }

    /**
     * Classifica as questões de um caderno. A disciplina de cada questão leva em conta as vizinhas (os cadernos agrupam as
     * questões por disciplina) e, se houver, as disciplinas do edital do concurso. Depois, a folha dentro da disciplina.
     * @param list<array{n:int, texto:string}> $questoes
     * @param list<string> $doEdital disciplinas do edital do concurso (podem faltar)
     * @param array{nota_min?:float, margem_min?:float, janela?:int} $limites
     * @param array<int, ?string> $secoes disciplina pelos títulos do caderno (RegrasClassificacaoLocal::secoes), quando houver
     * @return array<int, array{disciplina:?string, assunto:?string, nota:float, margem:float, confiante:bool, motivo:string}>
     */
    public static function classificarCaderno(array $questoes, array $indice, array $doEdital = [], array $limites = [], array $secoes = []): array
    {
        $notaMin = $limites['nota_min'] ?? 0.35;
        $margemMin = $limites['margem_min'] ?? 1.25;
        $janela = $limites['janela'] ?? 2;
        $porQuestao = [];
        foreach ($questoes as $i => $q) {
            $notas = self::pontuar($q['texto'], $indice);
            $dn = self::notasDisciplinas($notas, $indice);
            if ($doEdital) foreach ($dn as $d => $v) if (in_array($d, $doEdital, true)) $dn[$d] = $v * 1.3;
            $total = array_sum($dn) ?: 1.0;
            $porQuestao[$i] = ['notas' => $notas, 'disc' => array_map(fn($v) => $v / $total, $dn)];
        }
        $r = [];
        $qtd = count($questoes);
        $chaves = array_keys($questoes);
        foreach ($chaves as $pos => $i) {
            // disciplina: soma das proporções da própria questão (peso 2) e das vizinhas (peso 1)
            $soma = [];
            for ($j = max(0, $pos - $janela); $j <= min($qtd - 1, $pos + $janela); $j++) {
                $peso = $j === $pos ? 2.0 : 1.0;
                foreach ($porQuestao[$chaves[$j]]['disc'] as $d => $v) $soma[$d] = ($soma[$d] ?? 0) + $peso * $v;
            }
            arsort($soma);
            $disc = array_key_first($soma);
            $vals = array_values($soma);
            $margemDisc = count($vals) > 1 && $vals[1] > 0 ? $vals[0] / $vals[1] : 9.9;
            $n = $questoes[$i]['n'];
            if (($secoes[$n] ?? null) !== null && isset($indice['disc'][$secoes[$n]])) { $disc = $secoes[$n]; $margemDisc = 9.9; }
            if ($disc === null) { $r[$n] = ['disciplina' => null, 'assunto' => null, 'nota' => 0.0, 'margem' => 0.0, 'confiante' => false, 'motivo' => 'sem termos conhecidos']; continue; }
            $folhas = array_filter($porQuestao[$i]['notas'], fn($k) => $indice['folhas'][$k]['disciplina'] === $disc, ARRAY_FILTER_USE_KEY);
            $notas = array_values($folhas);
            $nota = $notas[0] ?? 0.0;
            $margem = count($notas) > 1 && $notas[1] > 0 ? $nota / $notas[1] : ($nota > 0 ? 9.9 : 0.0);
            $assunto = $folhas ? $indice['folhas'][array_key_first($folhas)]['codigo'] : null;
            $motivo = 'ok';
            if ($margemDisc < 1.15) $motivo = 'disciplina incerta';
            elseif ($nota < $notaMin) $motivo = 'nota baixa';
            elseif ($margem < $margemMin) $motivo = 'empate entre folhas';
            $r[$n] = ['disciplina' => $disc, 'assunto' => $assunto, 'nota' => round($nota, 3), 'margem' => round($margem, 2),
                'confiante' => $motivo === 'ok', 'motivo' => $motivo];
        }
        return $r;
    }

    /**
     * Reconhecedor de títulos de seção ("Língua Portuguesa", "Legislação EBSERH", "Políticas Públicas de Saúde"): para cada
     * disciplina, o vocabulário do nome, dos apelidos e dos nomes que os editais dão a ela (rótulos dos tópicos cujas
     * chaves são todas dessa disciplina).
     * @param array<string, array{nome:string, apelidos:list<string>}> $disciplinas
     * @param list<array{rotulo:string, chaves:list<string>, ocorrencias?:int}> $topicos
     * @return array{exatos:array<string,string>, termos:array<string,array<string,float>>}
     */
    public static function reconhecedor(array $disciplinas, array $topicos): array
    {
        $exatos = [];
        $bag = [];
        foreach ($disciplinas as $d => $x) {
            foreach (array_merge([$x['nome']], $x['apelidos']) as $nome) {
                $exatos[RegrasQuestoes::dobrarTexto($nome)] = $d;
                foreach (self::termos($nome) as $t) $bag[$d][$t] = ($bag[$d][$t] ?? 0) + 3;
            }
        }
        $porRotulo = [];
        foreach ($topicos as $tp) {
            $ds = array_values(array_unique(array_map(fn($k) => explode(':', $k)[0], $tp['chaves'])));
            if (count($ds) !== 1 || !isset($disciplinas[$ds[0]])) continue;
            $porRotulo[$tp['rotulo']][$ds[0]] = ($porRotulo[$tp['rotulo']][$ds[0]] ?? 0) + (int)($tp['ocorrencias'] ?? 1);
        }
        foreach ($porRotulo as $rotulo => $cont) {
            arsort($cont);
            $d = array_key_first($cont);
            if ($cont[$d] < 0.7 * array_sum($cont)) continue;   // rótulo que mistura disciplinas não ensina nada
            $exatos[RegrasQuestoes::dobrarTexto($rotulo)] ??= $d;
            foreach (array_unique(self::termos($rotulo)) as $t) $bag[$d][$t] = ($bag[$d][$t] ?? 0) + log(1 + $cont[$d]);
        }
        $df = [];
        foreach ($bag as $ts) foreach ($ts as $t => $_) $df[$t] = ($df[$t] ?? 0) + 1;
        $n = max(1, count($bag));
        $termos = [];
        foreach ($bag as $d => $ts) {
            $norma = 0.0;
            foreach ($ts as $t => $w) { $ts[$t] = log(1 + $w) * log(1 + $n / $df[$t]); $norma += $ts[$t] ** 2; }
            // raiz da norma: disciplina de vocabulário curto ("Saúde (geral)") não engole as de vocabulário rico
            $norma = sqrt(sqrt($norma)) ?: 1.0;
            foreach ($ts as $t => $w) $termos[$t][$d] = $w / $norma;
        }
        return ['exatos' => $exatos, 'termos' => $termos];
    }

    /** Disciplina de um título de seção, ou null se não houver uma clara. */
    public static function disciplinaDoTitulo(string $titulo, array $rec): ?string
    {
        $exato = $rec['exatos'][RegrasQuestoes::dobrarTexto($titulo)] ?? null;
        if ($exato !== null) return $exato;
        $notas = [];
        $ts = array_values(array_unique(self::termos($titulo)));
        // "Legislação" + nome do órgão (sigla ou nome próprio desconhecido): legislação específica do órgão
        if (($ts[0] ?? '') === 'legisl' && count($ts) > 1 && array_filter(array_slice($ts, 1), fn($t) => !isset($rec['termos'][$t]))) return 'leg';
        foreach ($ts as $t) foreach ($rec['termos'][$t] ?? [] as $d => $w) $notas[$d] = ($notas[$d] ?? 0) + $w;
        if (!$notas) return null;
        arsort($notas);
        $v = array_values($notas);
        $melhor = $v[0] / sqrt(max(1, count($ts)));
        return $melhor >= 0.3 && (count($v) < 2 || $v[0] >= 1.3 * $v[1]) ? (string)array_key_first($notas) : null;
    }

    /**
     * Disciplina de cada questão pelos títulos de seção do caderno: a questão fica com o último título antes dela.
     * "Conhecimentos específicos" vale a disciplina do cargo (reconhecida no nome do caderno); "conhecimentos
     * básicos/gerais" só fecha a seção anterior.
     * @param list<array{n:int, texto:string}> $questoes
     * @return array<int, ?string> número da questão => disciplina (ou null)
     */
    public static function secoes(string $texto, array $questoes, array $rec, string $nomeCaderno = ''): array
    {
        $cargo = $nomeCaderno !== '' ? self::disciplinaDoTitulo(str_replace(['-', '_'], ' ', $nomeCaderno), $rec) : null;
        // títulos: blocos curtos (entre linhas vazias) com cara de título, logo antes do número de uma questão ou de um
        // "ATENÇÃO"; linhas que se repetem no caderno (cabeçalho de página) não contam
        $linhas = preg_split('/\n/', $texto);
        $repetidas = array_filter(array_count_values(array_map('trim', $linhas)), fn($n) => $n >= 3);
        $blocos = [];
        $pos = 0;
        $atual = null;
        foreach ($linhas as $linha) {
            $l = trim($linha);
            if ($l === '' || isset($repetidas[$l])) { if ($atual) { $blocos[] = $atual; $atual = null; } $pos += strlen($linha) + 1; continue; }
            $atual ??= ['pos' => $pos, 'linhas' => []];
            $atual['linhas'][] = $l;
            $pos += strlen($linha) + 1;
        }
        if ($atual) $blocos[] = $atual;
        $titulos = [];
        foreach ($blocos as $i => $b) {
            if (count($b['linhas']) > 3) continue;
            $seguinte = $blocos[$i + 1]['linhas'][0] ?? '';
            if (!preg_match('/^\d{1,3}$|^ATEN[ÇC][ÃA]O|^Texto\b/u', $seguinte)) continue;
            $tituloLinhas = [];
            $marcador = false;
            $ok = true;
            foreach ($b['linhas'] as $l) {
                if (mb_strlen($l) > 90 || preg_match('/[.,;:?!]$|^\(?[A-E]\)|P[ÁA]GINA/u', $l)) { $ok = false; break; }
                if (preg_match('/CONHECIMENTOS\s+ESPEC[ÍI]FICOS|ESPECIALIZADOS/iu', $l)) { $titulos[] = [$b['pos'], $cargo]; $marcador = true; continue; }
                if (preg_match('/CONHECIMENTOS\s+(B[ÁA]SICOS|GERAIS|COMUNS)/iu', $l)) { $titulos[] = [$b['pos'], null]; $marcador = true; continue; }
                $tituloLinhas[] = $l;
            }
            if (!$ok || !$tituloLinhas) continue;
            $titulo = implode(' ', $tituloLinhas);
            $palavras = array_values(array_filter(preg_split('/\s+/u', $titulo), fn($w) => mb_strlen($w) > 3));
            $maiusculas = count(array_filter($palavras, fn($w) => preg_match('/^\p{Lu}/u', $w)));
            if (!$palavras || $maiusculas < 0.6 * count($palavras) || count($palavras) > 10) continue;
            // título não reconhecido também fecha a seção anterior (as questões seguintes ficam com o conteúdo)
            $titulos[] = [$b['pos'] + ($marcador ? 1 : 0), self::disciplinaDoTitulo($titulo, $rec)];
        }
        // posição de cada questão: o começo do texto dela no caderno (comparando sem espaços)
        $semEspaco = '';
        $mapa = [];
        $len = strlen($texto);
        for ($i = 0; $i < $len; $i++) {
            $c = $texto[$i];
            if ($c === ' ' || $c === "\n" || $c === "\t" || $c === "\r") continue;
            $semEspaco .= $c;
            $mapa[] = $i;
        }
        $r = [];
        $desde = 0;
        foreach ($questoes as $q) {
            $agulha = substr((string)preg_replace('/\s+/', '', $q['texto']), 0, 40);
            $k = $agulha !== '' ? strpos($semEspaco, $agulha, $desde) : false;
            if ($k === false && $agulha !== '') $k = strpos($semEspaco, $agulha);
            if ($k === false) { $r[$q['n']] = null; continue; }
            $desde = $k;
            $p = $mapa[$k];
            $d = null;
            foreach ($titulos as [$tp, $td]) { if ($tp < $p) $d = $td; else break; }
            $r[$q['n']] = $d;
        }
        return $r;
    }
}
