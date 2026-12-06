<?php
declare(strict_types=1);

namespace DizTudo\Domain;

/**
 * Separação dos cadernos de prova em questões e classificação por disciplina e assunto, para medir o que cada banca
 * mais cobra. Regras puras: o texto entra, a lista de questões sai; a classificação é pedida à IA com uma lista
 * fechada de códigos (a mesma para todas as bancas), e a resposta é conferida aqui.
 *
 * Piloto: Cebraspe (itens Certo/Errado) e FGV (múltipla escolha); assuntos detalhados para Língua Portuguesa,
 * Direito Constitucional e Direito Administrativo. As demais disciplinas recebem só a disciplina.
 */
final class RegrasQuestoes
{
    public const BANCAS_PILOTO = ['cebraspe', 'fgv'];
    public const MIN_QUESTOES = 10;          // menos que isso: o caderno não foi lido direito
    public const MAX_CARACTERES = 300;       // por questão, no pedido à IA
    public const POR_PEDIDO = 130;           // questões por pedido (um caderno da Cebraspe cabe inteiro)

    public const DISCIPLINAS = [
        'por' => 'Língua Portuguesa', 'ing' => 'Língua Inglesa', 'esp' => 'Língua Espanhola',
        'rlm' => 'Raciocínio Lógico e Matemática', 'inf' => 'Informática e Tecnologia da Informação', 'est' => 'Estatística',
        'con' => 'Direito Constitucional', 'adm' => 'Direito Administrativo', 'civ' => 'Direito Civil',
        'pcv' => 'Direito Processual Civil', 'pen' => 'Direito Penal', 'ppe' => 'Direito Processual Penal',
        'tra' => 'Direito do Trabalho', 'ptr' => 'Direito Processual do Trabalho', 'tri' => 'Direito Tributário',
        'fin' => 'Direito Financeiro, Orçamento e AFO', 'pre' => 'Direito Previdenciário', 'amb' => 'Direito Ambiental',
        'emp' => 'Direito Empresarial', 'hum' => 'Direitos Humanos', 'leg' => 'Legislação específica do órgão',
        'gpu' => 'Administração Pública e Gestão', 'agr' => 'Administração Geral', 'ctb' => 'Contabilidade',
        'aud' => 'Auditoria e Controle', 'eco' => 'Economia', 'arq' => 'Arquivologia', 'eti' => 'Ética, Integridade e Atualidades',
        'sau' => 'Saúde', 'edu' => 'Educação e Pedagogia', 'eng' => 'Engenharia e Arquitetura', 'seg' => 'Segurança Pública',
        'out' => 'Outros conhecimentos específicos',
    ];

    /** Assuntos por disciplina do piloto (código da disciplina => código do assunto => nome). */
    public const ASSUNTOS = [
        'por' => [
            'p01' => 'Compreensão e interpretação de textos', 'p02' => 'Tipologia e gêneros textuais', 'p03' => 'Coesão e coerência',
            'p04' => 'Ortografia e acentuação', 'p05' => 'Classes de palavras e morfologia', 'p06' => 'Sintaxe da oração e do período',
            'p07' => 'Concordância verbal e nominal', 'p08' => 'Regência', 'p09' => 'Crase', 'p10' => 'Colocação pronominal',
            'p11' => 'Pontuação', 'p12' => 'Reescrita e reorganização de frases', 'p13' => 'Semântica e sentido das palavras',
            'p14' => 'Conectivos e relações de sentido', 'p15' => 'Redação oficial',
        ],
        'con' => [
            'c01' => 'Teoria da Constituição e princípios fundamentais', 'c02' => 'Direitos e deveres individuais e coletivos',
            'c03' => 'Remédios constitucionais', 'c04' => 'Direitos sociais', 'c05' => 'Nacionalidade',
            'c06' => 'Direitos políticos e partidos', 'c07' => 'Organização do Estado e competências',
            'c08' => 'Administração pública e servidores (arts. 37 a 41)', 'c09' => 'Poder Legislativo e processo legislativo',
            'c10' => 'Poder Executivo', 'c11' => 'Poder Judiciário', 'c12' => 'Funções essenciais à Justiça',
            'c13' => 'Controle de constitucionalidade', 'c14' => 'Defesa do Estado e das instituições',
            'c15' => 'Tributação e orçamento na Constituição', 'c16' => 'Ordem econômica e social',
        ],
        'adm' => [
            'a01' => 'Princípios da Administração Pública', 'a02' => 'Organização administrativa', 'a03' => 'Poderes administrativos',
            'a04' => 'Atos administrativos', 'a05' => 'Agentes públicos e Lei 8.112/1990', 'a06' => 'Processo administrativo (Lei 9.784/1999)',
            'a07' => 'Licitações e contratos', 'a08' => 'Serviços públicos e concessões', 'a09' => 'Responsabilidade civil do Estado',
            'a10' => 'Controle da Administração', 'a11' => 'Improbidade administrativa', 'a12' => 'Bens públicos',
            'a13' => 'Intervenção do Estado na propriedade', 'a14' => 'Acesso à informação e proteção de dados',
        ],
    ];

    /** Separa um caderno conforme o formato da banca. @return list<array{n:int, texto:string, contexto:string}> */
    public static function separar(string $banca, string $texto): array
    {
        $texto = self::limpar($texto);
        return $banca === 'cebraspe' ? self::separarCertoErrado($texto) : self::separarMultipla($texto);
    }

    /** Tira cabeçalhos e rodapés de página repetidos, quebras de página e espaços estranhos. */
    public static function limpar(string $t): string
    {
        $t = str_replace(["\r\n", "\r", "\f", "\u{00A0}"], ["\n", "\n", "\n", ' '], $t);
        $t = (string)preg_replace('/[^\P{C}\n\t]/u', ' ', $t);   // caracteres de controle
        $linhas = explode("\n", $t);
        $conta = array_count_values(array_filter(array_map('trim', $linhas), fn($l) => $l !== '' && mb_strlen($l) < 120));
        $repetidas = array_filter($conta, fn($n, $l) => $n >= 3 && !preg_match('/^\d{1,3}$|^\(?[A-E]\)/u', $l), ARRAY_FILTER_USE_BOTH);
        $linhas = array_filter($linhas, fn($l) => !isset($repetidas[trim($l)]) && !preg_match('/^\s*(espa[çc]o livre|rascunho)\s*$/iu', $l));
        return trim((string)preg_replace("/\n{3,}/", "\n\n", implode("\n", $linhas)));
    }

    /**
     * Cebraspe: cada item é um parágrafo que começa pelo número ("12 O texto..."), em sequência 1, 2, 3...
     * O comando ("Julgue os itens a seguir, relativos a...") vem antes do grupo e vira o contexto dos itens.
     */
    public static function separarCertoErrado(string $t): array
    {
        preg_match_all('/(?:^|\n)(\d{1,3}) (?=[^\s\d])/u', $t, $m, PREG_OFFSET_CAPTURE);
        $inicios = [];
        $esperado = 1;
        foreach ($m[1] as [$num, $pos]) {
            if ((int)$num !== $esperado) continue;
            $inicios[] = [(int)$num, $pos];
            $esperado++;
        }
        $itens = [];
        $contexto = self::comando(substr($t, 0, $inicios[0][1] ?? 0));
        foreach ($inicios as $i => [$n, $pos]) {
            $fim = $inicios[$i + 1][1] ?? strlen($t);
            $bloco = substr($t, $pos, $fim - $pos);
            $partes = preg_split("/\n\s*\n/", $bloco, 2);
            $item = trim((string)preg_replace('/^\d{1,3}\s+/', '', $partes[0]));
            $itens[] = ['n' => $n, 'texto' => self::uma_linha($item), 'contexto' => $contexto];
            if (isset($partes[1]) && ($c = self::comando($partes[1])) !== '') $contexto = $c;   // novo comando para os próximos itens
        }
        return $itens;
    }

    /**
     * Múltipla escolha (FGV e outras): a questão começa pelo número sozinho na linha ("12") ou seguido de ponto/traço
     * ("12. ", "Questão 12"), em sequência, e tem alternativas "(A)" ou "A)". Títulos de seção curtos ("Língua
     * Portuguesa") viram o contexto das questões seguintes.
     */
    public static function separarMultipla(string $t): array
    {
        preg_match_all('/(?:^|\n)[ \t]*(?:Quest[ãa]o[ \t]*)?(\d{1,3})[ \t]*(?:[\.\)–-][ \t]+|\n)/u', $t, $m, PREG_OFFSET_CAPTURE);
        $inicios = [];
        $esperado = 1;
        foreach ($m[1] as $k => [$num, $pos]) {
            if ((int)$num !== $esperado) continue;
            $inicios[] = [(int)$num, $m[0][$k][1], $m[0][$k][1] + strlen($m[0][$k][0])];
            $esperado++;
        }
        $itens = [];
        $secao = self::secao(substr($t, 0, $inicios[0][1] ?? 0));
        foreach ($inicios as $i => [$n, $ini, $corpo]) {
            $fim = $inicios[$i + 1][1] ?? strlen($t);
            $bloco = substr($t, $corpo, $fim - $corpo);
            if (!preg_match('/(^|\s)\(?[AaBb]\)\s/u', $bloco)) continue;   // sem alternativas: não é questão
            // o título de seção da próxima questão costuma vir no fim deste bloco
            $proxSecao = self::secao($bloco, true);
            $enunciado = $proxSecao !== '' ? mb_substr($bloco, 0, max(0, mb_strrpos($bloco, $proxSecao) ?: mb_strlen($bloco))) : $bloco;
            $itens[] = ['n' => $n, 'texto' => self::uma_linha($enunciado), 'contexto' => $secao];
            if ($proxSecao !== '') $secao = $proxSecao;
        }
        return $itens;
    }

    /** Último parágrafo que parece um comando da Cebraspe. */
    private static function comando(string $t): string
    {
        $pars = array_reverse(preg_split("/\n\s*\n/", $t));
        foreach ($pars as $p) {
            if (preg_match('/julgue|a respeito d|acerca d|com rela[çc][ãa]o a|no que se refere|considerando|tendo em vista/iu', $p)) {
                return mb_substr(self::uma_linha($p), 0, 300);
            }
        }
        return '';
    }

    /** Título de seção (linha curta com nome de disciplina) no texto; com $fim, só no fim do bloco. */
    private static function secao(string $t, bool $fim = false): string
    {
        $linhas = array_values(array_filter(array_map('trim', explode("\n", $t)), fn($l) => $l !== ''));
        if ($fim) $linhas = array_slice($linhas, -3);
        foreach (array_reverse($linhas) as $l) {
            if (mb_strlen($l) <= 70 && !preg_match('/[\.\?;:]$|^\(?[A-E]\)/u', $l)
                && preg_match('/^(l[íi]ngua|portugu[êe]s|direito|racioc[íi]nio|matem[áa]tica|inform[áa]tica|conhecimentos|legisla[çc][ãa]o|no[çc][õo]es|tecnologia|administra[çc][ãa]o|contabilidade|economia|estat[íi]stica|[ée]tica|atualidades|auditoria|arquivologia)/iu', $l)) return $l;
        }
        return '';
    }

    private static function uma_linha(string $s): string
    {
        return trim((string)preg_replace('/\s+/u', ' ', $s));
    }

    /** Resumo do texto da questão, para reconhecer a mesma questão em cadernos diferentes do mesmo concurso. */
    public static function hash(string $texto): string
    {
        $t = RegrasConsultaAcervo::dobrar((string)preg_replace('/[^\p{L}\p{N}]+/u', '', mb_substr($texto, 0, 400)));
        return substr(sha1($t), 0, 16);
    }

    /** Pedido à IA para um grupo de questões (já separadas). */
    public static function prompt(string $banca, array $questoes): string
    {
        $disc = implode('; ', array_map(fn($k, $v) => "$k=$v", array_keys(self::DISCIPLINAS), self::DISCIPLINAS));
        $ass = '';
        foreach (self::ASSUNTOS as $d => $lista) $ass .= "\n" . self::DISCIPLINAS[$d] . ': ' . implode('; ', array_map(fn($k, $v) => "$k=$v", array_keys($lista), $lista));
        $linhas = [];
        $ultimo = null;
        foreach ($questoes as $q) {
            if ($q['contexto'] !== '' && $q['contexto'] !== $ultimo) { $linhas[] = '[contexto: ' . $q['contexto'] . ']'; $ultimo = $q['contexto']; }
            $linhas[] = $q['n'] . ') ' . mb_substr($q['texto'], 0, self::MAX_CARACTERES);
        }
        return "Classifique cada questão de concurso público brasileiro (banca $banca) por disciplina e, quando houver lista, por assunto. "
            . "Use o contexto (comando ou título da seção) quando o texto da questão sozinho não bastar.\n"
            . "Códigos de disciplina: $disc.\nCódigos de assunto (só para estas disciplinas; nas demais use \"\"):$ass\n"
            . 'Responda SOMENTE com JSON válido, um objeto por questão, sem comentários: [{"n":1,"d":"por","a":"p01"}]' . "\n\nQuestões:\n"
            . implode("\n", $linhas);
    }

    /**
     * Confere a resposta da IA: só códigos conhecidos, assunto só da disciplina certa.
     * @return array<int, array{disciplina:string, assunto:?string}> número => classificação
     */
    public static function lerClassificacao(mixed $resposta, array $numeros): array
    {
        if (is_array($resposta) && isset($resposta['questoes'])) $resposta = $resposta['questoes'];
        if (!is_array($resposta)) return [];
        $validos = array_flip($numeros);
        $r = [];
        foreach ($resposta as $x) {
            if (!is_array($x)) continue;
            $n = (int)($x['n'] ?? 0);
            $d = (string)($x['d'] ?? '');
            if (!isset($validos[$n]) || !isset(self::DISCIPLINAS[$d])) continue;
            $a = (string)($x['a'] ?? '');
            $r[$n] = ['disciplina' => $d, 'assunto' => isset(self::ASSUNTOS[$d][$a]) ? $a : null];
        }
        return $r;
    }

    /** JSON da resposta da IA, tolerando cercas de código e texto antes/depois. */
    public static function json(string $texto): mixed
    {
        $t = trim((string)preg_replace('/^```(?:json)?|```$/m', '', trim($texto)));
        $i = strcspn($t, '[{');
        $j = max((int)strrpos($t, ']'), (int)strrpos($t, '}'));
        return $i < strlen($t) && $j > $i ? json_decode(substr($t, $i, $j - $i + 1), true) : null;
    }
}
