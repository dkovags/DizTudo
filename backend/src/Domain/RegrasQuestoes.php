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
    public const MAX_CARACTERES = 700;       // por questão, no pedido à IA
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

    /** Blocos de conhecimento de uma prova ou edital. */
    public const BLOCOS = ['basicos', 'especificos', 'especializados', 'complementares'];

    /** @var array{0:array<string,string>,1:array<string,array<string,string>>}|\Closure|null taxonomia do banco (ou função que a lê) */
    private static array|\Closure|null $taxonomia = null;

    /**
     * Usa a taxonomia do banco (diztudo.disciplinas e diztudo.assuntos) no lugar das constantes, que ficam como reserva.
     * Aceita uma função, chamada só quando alguém precisar da taxonomia; se ela falhar ou voltar vazia, valem as constantes.
     * @param \Closure(): array{0:array<string,string>,1:array<string,array<string,string>>}|array|null $t
     */
    public static function usarTaxonomia(array|\Closure|null $t): void
    {
        self::$taxonomia = $t;
    }

    /** @return array{0:array<string,string>,1:array<string,array<string,string>>} */
    private static function taxonomia(): array
    {
        if (self::$taxonomia instanceof \Closure) {
            try { $t = (self::$taxonomia)(); } catch (\Throwable) { $t = null; }
            self::$taxonomia = is_array($t) && !empty($t[0]) ? $t : [self::DISCIPLINAS, self::ASSUNTOS];
        }
        return self::$taxonomia ?? [self::DISCIPLINAS, self::ASSUNTOS];
    }

    /** Disciplinas em uso (código => nome). @return array<string,string> */
    public static function disciplinas(): array
    {
        return self::taxonomia()[0];
    }

    /** Assuntos em uso (disciplina => código => nome); só as disciplinas com lista de assuntos. @return array<string,array<string,string>> */
    public static function assuntos(): array
    {
        return self::taxonomia()[1];
    }

    /** Catálogo de navegação: uma entrada por conteúdo elegível, com seu assunto pai quando existente. */
    public static function catalogoNavegacao(): array
    {
        $ds = self::disciplinas();
        $as = self::assuntos();
        $hs = self::hierarquia();
        $linhas = [];
        foreach ($as as $d => $nomes) {
            if (!isset($ds[$d])) continue;
            foreach ($nomes as $a => $nome) {
                $m = $hs[$d][$a] ?? [];
                if (($m['elegivel'] ?? true) === false || (int)($m['nivel'] ?? 2) === 1) continue;
                $pai = $m['pai'] ?? null;
                $linhas[] = ['disciplina' => (string)$d, 'assunto' => $pai !== null && isset($nomes[$pai]) ? (string)$pai : null,
                    'nomeAssunto' => $pai !== null ? ($nomes[$pai] ?? null) : null,
                    'conteudo' => (string)$a, 'nomeConteudo' => (string)$nome];
            }
        }
        return ['disciplinas' => $ds, 'conteudos' => $linhas, 'versao' => self::versaoTaxonomia()];
    }

    /**
     * Versão da taxonomia em uso (disciplinas e assuntos, do banco ou das constantes): 12 caracteres do sha1 da lista.
     * Gravada em cada caderno classificado, para saber o que reclassificar quando a lista mudar.
     */
    public static function versaoTaxonomia(): string
    {
        return substr(sha1(json_encode([self::disciplinas(), self::assuntos()], JSON_UNESCAPED_UNICODE)), 0, 12);
    }

    /** De que gabarito é o arquivo: definitivo, preliminar ou sem indicação ("gabarito"), pelo tipo do acervo. */
    public static function fonteDoGabarito(string $tipo): string
    {
        return match ($tipo) { 'gabarito_definitivo' => 'definitivo', 'gabarito_preliminar' => 'preliminar', default => 'gabarito' };
    }

    /**
     * Junta os gabaritos lidos por fonte: a resposta em uso é a do definitivo, senão a do gabarito sem indicação, senão a
     * do preliminar; a do preliminar fica à parte.
     * @param list<int> $numeros
     * @param array<string, array<int,string>> $pares fonte => número => resposta
     * @return array<int, array{gabarito:?string, gabarito_fonte:?string, gabarito_preliminar:?string}>
     */
    public static function combinarGabaritos(array $numeros, array $pares): array
    {
        $r = [];
        foreach ($numeros as $n) {
            $g = null;
            $fonte = null;
            foreach (['definitivo', 'gabarito', 'preliminar'] as $f) {
                if (($v = self::resposta($pares[$f][$n] ?? null)) !== null) { $g = $v; $fonte = $f; break; }
            }
            $p = self::resposta($pares['preliminar'][$n] ?? null);
            if ($g !== null || $p !== null) $r[$n] = ['gabarito' => $g, 'gabarito_fonte' => $fonte, 'gabarito_preliminar' => $p];
        }
        return $r;
    }

    /** Respostas aceitas no gabarito (as mesmas da restrição do banco, migração bancas/004). */
    public const RESPOSTAS = ['A', 'B', 'C', 'D', 'E', 'X'];

    /** Resposta do gabarito na forma gravada: A a E (C e E também como Certo/Errado) e X (anulada); qualquer outra coisa → null. */
    public static function resposta(mixed $r): ?string
    {
        $r = is_string($r) ? strtoupper(trim($r)) : null;
        return in_array($r, self::RESPOSTAS, true) ? $r : null;
    }

    public const FORMATOS = ['certo_errado', 'multipla', 'misto'];
    public const TIPOS = ['certo_errado', 'multipla_4', 'multipla_5', 'multipla'];

    /**
     * Separa um caderno conforme o formato da prova, detectado no texto (não pela banca: a Cebraspe também aplica
     * múltipla escolha, e Quadrix, Consulplan e IBGP também aplicam certo ou errado). Cada questão sai com o tipo
     * (certo_errado, multipla_4, multipla_5 ou multipla). $formato devolve o formato do caderno.
     * @return list<array{n:int, texto:string, contexto:string, tipo:string}>
     */
    public static function separar(string $banca, string $texto, ?string &$formato = null): array
    {
        $t = self::limpar($texto);
        $multipla = array_values(array_filter(self::separarMultipla($t), fn($q) => count($q['alternativas']) >= 2));
        $formato = self::formato($t, $multipla);
        if ($formato === 'multipla') return $multipla;
        $ce = self::separarCertoErrado($t);
        if ($formato === 'certo_errado' || !$multipla) return $ce;
        // misto: os itens de certo ou errado vêm antes das questões de múltipla escolha, na mesma numeração
        $primeira = min(array_column($multipla, 'n'));
        return array_merge(array_values(array_filter($ce, fn($q) => $q['n'] < $primeira)), $multipla);
    }

    /**
     * Formato do caderno: a instrução de certo ou errado da capa ("campo designado com o código C, caso julgue o item
     * CERTO") decide; com ela e também questões de múltipla escolha (3 ou mais, com alternativas), é misto. Sem a
     * instrução: múltipla escolha se houver questões com alternativas; senão, certo ou errado se a numeração dos itens
     * bastar. "Julgue os itens" sozinho não decide: aparece em questões de múltipla escolha do tipo "I, II e III".
     * @param list<array{alternativas:list<string>}>|null $multipla saída de separarMultipla, se já houver
     */
    public static function formato(string $textoLimpo, ?array $multipla = null): string
    {
        $multipla ??= array_values(array_filter(self::separarMultipla($textoLimpo), fn($q) => count($q['alternativas']) >= 2));
        $comAlternativas = count(array_filter($multipla, fn($q) => count($q['alternativas']) >= 4));
        $capa = mb_substr($textoLimpo, 0, 8000);
        $instrucaoCE = (bool)preg_match('/\bCERTO\b.{0,300}\bERRADO\b|c[óo]digo\s+C\b.{0,80}\bcerto\b/isu', $capa)
            && !preg_match('/\bCERTO\b.{0,40}(alternativa|op[çc][ãa]o)/iu', $capa);
        if ($instrucaoCE) return $comAlternativas >= 3 ? 'misto' : 'certo_errado';
        if ($comAlternativas >= 3) return 'multipla';
        $ce = count(self::separarCertoErrado($textoLimpo));
        return $ce >= self::MIN_QUESTOES || ($ce > 0 && !$multipla) ? 'certo_errado' : 'multipla';
    }

    /**
     * Índices da maior sequência de números consecutivos (n, n+1, n+2...) na ordem do texto, comece onde começar: os
     * cadernos de conhecimentos específicos da Cebraspe começam em 51, e outros em 21, 31, 41... Números fora da
     * sequência (linhas de texto numeradas, datas) ficam de fora.
     * @param list<int> $numeros @return list<int>
     */
    public static function sequencia(array $numeros): array
    {
        $melhor = [];
        $vistos = [];
        foreach ($numeros as $i => $inicio) {
            if (isset($vistos[$inicio]) || $inicio < 1) continue;
            $vistos[$inicio] = true;
            $seq = [$i];
            $esperado = $inicio + 1;
            for ($j = $i + 1, $n = count($numeros); $j < $n; $j++) {
                if ($numeros[$j] === $esperado) { $seq[] = $j; $esperado++; }
            }
            if (count($seq) > count($melhor) || (count($seq) === count($melhor) && $inicio === 1)) $melhor = $seq;
        }
        return $melhor;
    }

    /**
     * Sequência de questões de múltipla escolha: entre as sequências de números consecutivos, a que tem mais blocos com
     * alternativas. Assim as instruções numeradas da capa ("01. Você recebeu...") e as linhas numeradas do texto
     * (01, 02... na margem) não ganham das questões.
     * @param list<array{0:int,1:int,2:int}> $cand [número, início, início do corpo] na ordem do texto
     * @return list<int> índices de $cand
     */
    private static function sequenciaComAlternativas(string $t, array $cand): array
    {
        $temAlt = function (int $i, ?int $prox) use ($t, $cand): bool {
            $bloco = substr($t, $cand[$i][2], ($prox === null ? strlen($t) : $cand[$prox][1]) - $cand[$i][2]);
            return (bool)preg_match('/(^|\s)\(?[A-Ea-e]\)\s|\n[ \t]*\(?[A-E]\)\S/u', $bloco) || self::alternativasNaLinha($bloco) !== null;
        };
        $melhor = [];
        $melhorNota = [-1, -1];
        foreach ($cand as $i => [$inicio]) {
            if ($inicio < 1 || $inicio > 200) continue;   // o mesmo número pode abrir sequências diferentes (linha do texto e questão)
            $seq = [$i];
            $esperado = $inicio + 1;
            for ($j = $i + 1, $n = count($cand); $j < $n; $j++) {
                if ($cand[$j][0] === $esperado) { $seq[] = $j; $esperado++; }
            }
            $comAlt = 0;
            foreach ($seq as $k => $idx) if ($temAlt($idx, $seq[$k + 1] ?? null)) $comAlt++;
            $nota = [$comAlt, count($seq)];
            if ($nota > $melhorNota) { $melhor = $seq; $melhorNota = $nota; }
        }
        // Questões fora da ordem do texto (duas colunas extraídas 16, 20, 21, 17, 18, 19...) quebram a sequência acima no
        // primeiro número trocado. A alternativa: a maior faixa de números consecutivos em que cada número tem um
        // candidato seguido de alternativas antes do próximo candidato, na ordem em que aparecem no texto. Fica com ela
        // só se der mais questões com alternativas.
        // o bloco de cada candidato vai até o próximo candidato de número um pouco maior (n+1 a n+5): números soltos de
        // fórmulas e figuras no meio da questão não cortam as alternativas
        $proximo = function (int $i) use ($cand): ?int {
            for ($j = $i + 1, $n = count($cand); $j < $n; $j++) {
                if ($cand[$j][0] > $cand[$i][0] && $cand[$j][0] <= $cand[$i][0] + 5) return $j;
            }
            return null;
        };
        $faixa = self::faixaComAlternativas($cand, fn(int $i) => $temAlt($i, $proximo($i)));
        if (count($faixa) > $melhorNota[0]) {
            $comAlt = 0;
            foreach ($faixa as $k => $idx) if ($temAlt($idx, $faixa[$k + 1] ?? null)) $comAlt++;
            if ($comAlt > $melhorNota[0]) return $faixa;
        }
        return $melhor;
    }

    /**
     * Maior faixa de números consecutivos (n, n+1...) com, para cada número, o primeiro candidato que tem alternativas
     * logo depois, sem exigir que estejam em ordem no texto. Devolve os índices dos candidatos na ordem do texto.
     * @param list<array{0:int,1:int,2:int}> $cand
     * @param \Closure(int): bool $temAlt
     * @return list<int>
     */
    private static function faixaComAlternativas(array $cand, \Closure $temAlt): array
    {
        // candidatos com alternativas de cada número; com mais de um (instruções numeradas da capa com "a) b)", números
        // dentro de fórmulas), fica o mais perto, na ordem do texto, do número vizinho já escolhido
        $todos = [];
        foreach ($cand as $i => [$numero]) {
            if ($numero >= 1 && $numero <= 200 && $temAlt($i)) $todos[$numero][] = $i;
        }
        $primeiro = [];
        foreach ($todos as $numero => $lista) if (count($lista) === 1) $primeiro[$numero] = $lista[0];
        foreach ([false, true] as $volta) {
            $nums = array_keys($todos);
            sort($nums);
            if ($volta) $nums = array_reverse($nums);
            foreach ($nums as $numero) {
                if (isset($primeiro[$numero])) continue;
                $depois = isset($primeiro[$numero - 1]);   // vizinho anterior: no empate, o candidato que vem depois dele
                $viz = $primeiro[$numero - 1] ?? $primeiro[$numero + 1] ?? null;
                if ($viz === null) { if ($volta) $primeiro[$numero] = $todos[$numero][0]; continue; }
                $nota = fn(int $i) => [abs($i - $viz), ($i > $viz) === $depois ? 0 : 1];
                $melhorI = $todos[$numero][0];
                foreach ($todos[$numero] as $i) if ($nota($i) < $nota($melhorI)) $melhorI = $i;
                $primeiro[$numero] = $melhorI;
            }
        }
        // faixa: começa num número com alternativas e segue enquanto o próximo com alternativas estiver a até 3 números
        // de distância (questões de fórmula perdem as alternativas na extração); vale o total com alternativas
        $melhor = [];
        $melhorNota = 0;
        foreach (array_keys($primeiro) as $ini) {
            if (isset($primeiro[$ini - 1])) continue;
            $nums = [$ini];
            $ult = $ini;
            for ($k = $ini + 1; $k <= $ult + 4 && $k <= 200; $k++) {
                if (isset($primeiro[$k])) { $nums[] = $k; $ult = $k; }
            }
            $nota = count($nums);
            if ($nota > $melhorNota || ($nota === $melhorNota && $ini === 1)) { $melhor = $nums; $melhorNota = $nota; }
        }
        if (!$melhor) return [];
        // os números que faltam no meio entram pelo primeiro candidato com o número depois do anterior (sem alternativas,
        // a questão cai na quarentena); sem candidato, fica o buraco
        $usados = array_flip(array_map(fn($n) => $primeiro[$n], $melhor));
        $idx = [];
        $antes = -1;
        for ($k = $melhor[0]; $k <= end($melhor); $k++) {
            if (isset($primeiro[$k])) { $idx[] = $antes = $primeiro[$k]; continue; }
            foreach ($cand as $i => [$numero]) {
                if ($numero === $k && $i > $antes && !isset($usados[$i])) { $idx[] = $antes = $i; $usados[$i] = true; break; }
            }
        }
        sort($idx);
        return $idx;
    }

    public const NIVEIS = ['fundamental', 'medio', 'superior'];

    /**
     * Nível do cargo do caderno: primeiro o que estiver escrito ("nível superior", "ensino médio") na descrição, no nome
     * do arquivo ou na capa; depois o nome do cargo (analista, auditor, procurador... = superior; técnico, assistente,
     * escrevente... = médio; auxiliar de serviços gerais, motorista... = fundamental). Sem certeza, null.
     */
    public static function nivel(string $descricao, string $nomeArquivo = '', string $capa = ''): ?string
    {
        foreach ([$descricao, str_replace(['_', '-'], ' ', $nomeArquivo), mb_substr($capa, 0, 3000)] as $t) {
            $d = self::dobrarTexto($t);
            if (preg_match('/\b(nivel|ensino|escolaridade)\s+(fundamental|medio|intermediario|superior)\b/u', $d, $m)) {
                return ['fundamental' => 'fundamental', 'medio' => 'medio', 'intermediario' => 'medio', 'superior' => 'superior'][$m[2]];
            }
        }
        $d = self::dobrarTexto($descricao . ' ' . str_replace(['_', '-'], ' ', $nomeArquivo));
        if (preg_match('/\b(tecnic[oa] (de |em )?enfermagem|tecnic[oa]|assistente administrativ|agente administrativ|escrevente|escriturari|auxiliar administrativ|assistente tecnic|oficial administrativ|agente de policia|soldado)/u', $d)) {
            return 'medio';
        }
        if (preg_match('/\b(analista|auditor|procurador|delegad|juiz|promotor|defensor|medic[oa]\b|engenheir|advogad|professor|contador|economista|psicolog|enfermeir|farmaceutic|nutricionista|odontolog|dentista|administrador|assistente social|arquitet|perit[oa]|especialista|pesquisador|consultor legislativo|bibliotecari|arquivista|estatistic|fisioterapeut|veterinari|diplomata|oficial de chancelaria)/u', $d)) {
            return 'superior';
        }
        if (preg_match('/\b(auxiliar de servicos gerais|servicos gerais|motorista|gari|vigia|merendeir|zelador|porteiro|operador de maquina)/u', $d)) {
            return 'fundamental';
        }
        return null;
    }

    /**
     * Conferência da separação de um caderno, sem IA. Devolve os problemas encontrados; os que bloqueiam (numeração com
     * buracos, alternativas incompletas, tipos misturados) mandam o caderno para revisão; os demais (gabarito ausente ou
     * incompleto) só ficam anotados, porque o gabarito costuma sair depois.
     * @param list<array{n:int, tipo?:string, alternativas?:list<string>}> $questoes
     * @return array{problemas:list<string>, bloqueia:bool}
     */
    public static function conferir(array $questoes, string $formato, ?int $comGabarito = null): array
    {
        $p = [];
        $n = count($questoes);
        $nums = array_column($questoes, 'n');
        if ($nums) {
            $buracos = (max($nums) - min($nums) + 1) - count(array_unique($nums));
            if ($buracos > 0) $p[] = "numeracao_com_buracos:$buracos";
        }
        $tipos = array_count_values(array_map(fn($q) => (string)($q['tipo'] ?? ''), $questoes));
        $incompletas = $tipos['multipla'] ?? 0;
        if ($incompletas > 0) $p[] = "alternativas_incompletas:$incompletas";
        $m4 = $tipos['multipla_4'] ?? 0;
        $m5 = $tipos['multipla_5'] ?? 0;
        if ($m4 > 0 && $m5 > 0) $p[] = 'tipos_misturados:' . min($m4, $m5);
        if ($comGabarito === 0) $p[] = 'sem_gabarito';
        elseif ($comGabarito !== null && $comGabarito < $n) $p[] = 'gabarito_incompleto:' . ($n - $comGabarito);
        $bloqueia = ($buracos ?? 0) > 0 || $incompletas > max(1, intdiv($n, 20)) || min($m4, $m5) > max(1, intdiv($n, 10));
        return ['problemas' => $p, 'bloqueia' => $bloqueia];
    }

    /** Tipo de uma questão de múltipla escolha pelo número de alternativas. */
    public static function tipoMultipla(int $alternativas): string
    {
        return match ($alternativas) { 4 => 'multipla_4', 5 => 'multipla_5', default => 'multipla' };
    }

    /**
     * Bloco de conhecimento de cada questão de um caderno (número => bloco ou null):
     *  1. títulos dentro do caderno ("CONHECIMENTOS BÁSICOS", "Conhecimentos Específicos", "PARTE II – CONHECIMENTOS
     *     ESPECIALIZADOS"...): cada questão fica com o último título antes dela;
     *  2. sem título antes da questão, o bloco do arquivo, pelo nome (Cebraspe: _CB1_, _CG1_ = básicos; _001_01 = cargo,
     *     específicos) ou pela descrição.
     * @param list<array{n:int, pos?:int}> $questoes saída de separar() para o mesmo texto
     * @return array<int, ?string>
     */
    public static function blocos(string $texto, array $questoes, string $nomeArquivo = '', string $descricao = ''): array
    {
        $t = self::limpar($texto);
        preg_match_all('/(?:^|\n)[ \t]*(?:PARTE[ \t]+[IVX]+[ \t]*[–:\-]?[ \t]*)?CONHECIMENTOS[ \t]+(B[ÁA]SICOS|GERAIS|COMUNS|ESPEC[ÍI]FICOS|ESPECIALIZADOS|COMPLEMENTARES)\b([^\n]{0,40})(?=\n|$)/iu',
            $t, $m, PREG_OFFSET_CAPTURE);
        $titulos = [];
        foreach ($m[1] as $k => [$nome, $pos]) {
            if (preg_match('/\b(e|ou)\b\s+(espec|b[áa]s|gera|comp)/iu', $m[2][$k][0])) continue;   // "básicos e específicos" (instruções da capa)
            $titulos[] = [$pos, self::blocoDoNome($nome)];
        }
        $doArquivo = self::blocoDoArquivo($nomeArquivo, $descricao);
        $r = [];
        foreach ($questoes as $q) {
            $b = null;
            foreach ($titulos as [$pos, $nome]) if (isset($q['pos']) && $pos < $q['pos']) $b = $nome;
            $r[(int)$q['n']] = $b ?? $doArquivo;
        }
        return $r;
    }

    /** Bloco pelo nome ou pela descrição do arquivo. */
    public static function blocoDoArquivo(string $nomeArquivo, string $descricao): ?string
    {
        if (preg_match('/_C[BG]\d+_/i', $nomeArquivo)) return 'basicos';
        if (preg_match('/_\d{3}_\d{2}[_.]/', $nomeArquivo)) return 'especificos';
        if (preg_match('/conhecimentos\s+(b[áa]sicos|gerais|comuns|espec[íi]ficos|especializados|complementares)/iu', $descricao, $x)) return self::blocoDoNome($x[1]);
        return null;
    }

    /** "Básicos", "Gerais", "Comuns" => basicos; "Específicos" => especificos; etc. */
    public static function blocoDoNome(string $nome): ?string
    {
        $n = self::dobrarTexto($nome);
        return match (true) {
            str_starts_with($n, 'basic'), str_starts_with($n, 'gera'), str_starts_with($n, 'comu') => 'basicos',
            str_starts_with($n, 'especific') => 'especificos',
            str_starts_with($n, 'especializ') => 'especializados',
            str_starts_with($n, 'complementar') => 'complementares',
            default => null,
        };
    }

    /** Tira cabeçalhos e rodapés de página repetidos, quebras de página e espaços estranhos. */
    public static function limpar(string $t): string
    {
        $t = str_replace(["\r\n", "\r", "\f", "\u{00A0}"], ["\n", "\n", "\n", ' '], $t);
        $t = (string)preg_replace('/[^\P{C}\n\t]/u', ' ', $t);   // caracteres de controle
        $linhas = explode("\n", $t);
        $conta = array_count_values(array_filter(array_map('trim', $linhas), fn($l) => $l !== '' && mb_strlen($l) < 120));
        // array_count_values transforma "4" em chave inteira: (string) antes do preg_match (strict_types)
        $repetidas = array_filter($conta, fn($n, $l) => $n >= 3 && !preg_match('/^\d{1,3}$|^\(?[A-Ea-e]\)|^[A-E] \S/u', (string)$l), ARRAY_FILTER_USE_BOTH);
        $linhas = array_filter($linhas, fn($l) => !isset($repetidas[trim($l)]) && !preg_match('/^\s*(espa[çc]o livre|rascunho)\s*$/iu', $l));
        return trim((string)preg_replace("/\n{3,}/", "\n\n", implode("\n", $linhas)));
    }

    /**
     * Cebraspe: cada item é um parágrafo que começa pelo número ("12 O texto..."), em sequência 1, 2, 3...
     * O comando ("Julgue os itens a seguir, relativos a...") vem antes do grupo e vira o contexto dos itens; um texto
     * longo antes do comando ("Texto CB2A1 ...") vira o texto-base dos itens seguintes.
     * @return list<array{n:int, texto:string, enunciado:string, alternativas:list<string>, contexto:string, base:string}>
     */
    public static function separarCertoErrado(string $t): array
    {
        preg_match_all('/(?:^|\n)(\d{1,3}) (?=[^\s\d])/u', $t, $m, PREG_OFFSET_CAPTURE);
        $inicios = array_map(fn($k) => [(int)$m[1][$k][0], $m[1][$k][1]], self::sequencia(array_map(fn($x) => (int)$x[0], $m[1])));
        $itens = [];
        $antes = substr($t, 0, $inicios[0][1] ?? 0);
        $contexto = self::comando($antes);
        $base = self::base($antes);
        foreach ($inicios as $i => [$n, $pos]) {
            $fim = $inicios[$i + 1][1] ?? strlen($t);
            $bloco = substr($t, $pos, $fim - $pos);
            $partes = preg_split("/\n\s*\n/", $bloco, 2);
            // Provas antigas sem linha em branco: o comando do próximo grupo vem colado no item ("... aguda. No que se
            // refere a X, julgue os itens a seguir."); separa o item do comando, que passa a valer para os próximos.
            if (($corte = self::comandoColado($partes[0], $bloco)) !== null) {
                $partes = [substr($partes[0], 0, $corte), substr($partes[0], $corte) . (isset($partes[1]) ? "\n\n" . $partes[1] : '')];
            }
            $item = self::uma_linha((string)preg_replace('/^\d{1,3}\s+/', '', $partes[0]));
            $itens[] = ['n' => $n, 'texto' => $item, 'enunciado' => $item, 'alternativas' => [], 'contexto' => $contexto, 'base' => $base, 'pos' => $pos,
                'tipo' => 'certo_errado'];
            if (isset($partes[1]) && ($c = self::comando($partes[1])) !== '') {   // novo comando (e talvez novo texto-base) para os próximos
                $contexto = $c;
                $nova = self::base($partes[1]);
                if ($nova !== '' || !preg_match('/\btexto|\btrecho|\bfragmento/iu', $c)) $base = $nova;
            }
        }
        return $itens;
    }

    /**
     * Múltipla escolha (FGV e outras): a questão começa pelo número sozinho na linha ("12") ou seguido de ponto/traço
     * ("12. ", "Questão 12"), em sequência, e tem alternativas "(A)" ou "A)". Títulos de seção curtos ("Língua
     * Portuguesa") viram o contexto das questões seguintes; um texto longo depois da última alternativa vira o
     * texto-base das questões seguintes.
     * @return list<array{n:int, texto:string, enunciado:string, alternativas:list<string>, contexto:string, base:string}>
     */
    public static function separarMultipla(string $t): array
    {
        preg_match_all('/(?:^|\n)[ \t]*(?:(?i:quest[ãa]o)[ \t]*)?(\d{1,3})(?:[ \t]*(?:[\.\)–-][ \t]+|(?=\n))|[ \t]+(?=[\p{Lu}“"‘\'(\[]))/u', $t, $m, PREG_OFFSET_CAPTURE);
        $cand = array_map(fn($k) => [(int)$m[1][$k][0], $m[0][$k][1], $m[0][$k][1] + strlen($m[0][$k][0])], array_keys($m[1]));
        $inicios = array_map(fn($k) => $cand[$k], self::sequenciaComAlternativas($t, $cand));
        $itens = [];
        $antes = substr($t, 0, $inicios[0][1] ?? 0);
        $secao = self::secao($antes);
        $base = self::base($antes);
        foreach ($inicios as $i => [$n, $ini, $corpo]) {
            $fim = $inicios[$i + 1][1] ?? strlen($t);
            $bloco = substr($t, $corpo, $fim - $corpo);
            if (!preg_match('/(^|\s)\(?[AaBb]\)\s|\n[ \t]*\(?[AB]\)\S/u', $bloco) && !self::alternativasNaLinha($bloco)) continue;   // sem alternativas: não é questão
            // o título de seção da próxima questão costuma vir no fim deste bloco
            $proxSecao = self::secao($bloco, true);
            $corpoQ = $proxSecao !== '' ? mb_substr($bloco, 0, max(0, mb_strrpos($bloco, $proxSecao) ?: mb_strlen($bloco))) : $bloco;
            [$enunciado, $alternativas, $resto] = self::alternativas($corpoQ);
            $itens[] = ['n' => $n, 'texto' => self::uma_linha($corpoQ), 'enunciado' => $enunciado, 'alternativas' => $alternativas, 'contexto' => $secao, 'base' => $base, 'pos' => $ini,
                'tipo' => self::tipoMultipla(count($alternativas))];
            if ($proxSecao !== '') { $secao = $proxSecao; $base = ''; }
            if (($nova = self::base($resto)) !== '') $base = $nova;
        }
        return $itens;
    }

    /** Separa enunciado, alternativas (A a E) e o que sobra depois da última (texto-base da próxima). @return array{string, list<string>, string} */
    private static function alternativas(string $q): array
    {
        $partes = preg_split('/(?:^|\n|\s)\(?([A-E])\)\s+/u', $q, -1, PREG_SPLIT_DELIM_CAPTURE);
        // "a)" em minúsculas (IBFC), só no começo da linha, para não pegar "alínea a)" no meio do enunciado
        if (count($partes) < 5) {
            $min = preg_split('/(?:^|\n)[ \t]*\(?([a-e])\)\s+/u', $q, -1, PREG_SPLIT_DELIM_CAPTURE);
            if (count($min) >= 5) {
                // duas colunas na mesma linha ("a) ... c) ..."): depois da primeira "a)" no começo da linha, também no meio
                $ini = strlen($min[0]);
                $resto = preg_split('/(?:^|\s)\(?([a-e])\)\s+/u', substr($q, $ini), -1, PREG_SPLIT_DELIM_CAPTURE);
                $letras = [];
                for ($i = 1; $i < count($resto); $i += 2) $letras[] = $resto[$i];
                $partes = count($letras) === count(array_unique($letras)) && count($letras) > (count($min) - 1) / 2 ? array_merge([$min[0]], array_slice($resto, 1)) : $min;
                for ($i = 1; $i < count($partes); $i += 2) $partes[$i] = strtoupper($partes[$i]);
            }
        }
        // "A)texto" sem espaço depois do parêntese (fórmulas, símbolos), só no começo da linha
        if (count($partes) < 5) {
            $junto = preg_split('/(?:^|\n)[ \t]*\(?([A-E])\)[ \t]*/u', $q, -1, PREG_SPLIT_DELIM_CAPTURE);
            if (count($junto) >= 7) $partes = $junto;
        }
        // sem "(A)" nem "A)": a Cebraspe de múltipla escolha escreve "A texto" no começo da linha
        if (count($partes) < 5 && ($naLinha = self::alternativasNaLinha($q)) !== null) $partes = $naLinha;
        $enunciado = self::uma_linha(array_shift($partes));
        // alternativas em duas colunas chegam fora de ordem (A, C, B, D): ordena pela letra quando não se repetem
        $pares = [];
        for ($i = 0; $i + 1 < count($partes); $i += 2) $pares[] = [$partes[$i], $partes[$i + 1]];
        $letras = array_column($pares, 0);
        $ordenadas = $letras;
        sort($ordenadas);
        $semRepetir = count($letras) === count(array_unique($letras));
        if ($semRepetir && $ordenadas !== $letras) {
            // a última alternativa da ordem do texto é a que leva o resto (texto-base da próxima)
            $ultimo = array_pop($pares);
            $sp = preg_split("/\n\s*\n/", $ultimo[1], 2);
            $sobra = $sp[1] ?? '';
            $pares[] = [$ultimo[0], $sp[0]];
            usort($pares, fn($a, $b) => strcmp($a[0], $b[0]));
            $partes = [];
            foreach ($pares as [$l, $txt]) array_push($partes, $l, $txt);
            if ($sobra !== '') $partes[count($partes) - 1] .= "\n\n" . $sobra;
        }
        $alts = [];
        $resto = '';
        for ($i = 0; $i + 1 < count($partes); $i += 2) {
            $txt = $partes[$i + 1];
            if ($partes[$i] === 'E' || $i + 3 >= count($partes)) {   // a última alternativa termina no primeiro parágrafo
                $sp = preg_split("/\n\s*\n/", $txt, 2);
                $txt = $sp[0];
                $resto = $sp[1] ?? '';
            }
            $alts[] = mb_substr(self::uma_linha($txt), 0, 600);
        }
        return [$enunciado, $alts, $resto];
    }

    /**
     * Alternativas "A texto", "B texto"... no começo da linha, sem parênteses, aceitas só em sequência (A, B, C e talvez
     * D e E), porque "A" no começo de uma linha também é artigo. Devolve as partes no formato do preg_split com as
     * letras capturadas ([enunciado, 'A', texto, 'B', texto, ...]) ou null.
     * @return list<string>|null
     */
    private static function alternativasNaLinha(string $q): ?array
    {
        if (!preg_match_all('/\n[ \t]*([A-E])[ \t]+(?=\S)/u', "\n" . $q, $m, PREG_OFFSET_CAPTURE)) return null;
        // a última sequência A, B, C... que comece em A (o enunciado pode ter uma linha começando por "A")
        $seq = [];
        foreach ($m[1] as $k => [$letra, $pos]) {
            $esperada = chr(ord('A') + count($seq));
            if ($letra === 'A') $seq = [[$m[0][$k][1], $m[0][$k][1] + strlen($m[0][$k][0])]];
            elseif ($seq && $letra === $esperada) $seq[] = [$m[0][$k][1], $m[0][$k][1] + strlen($m[0][$k][0])];
        }
        if (count($seq) < 3) return null;
        $t = "\n" . $q;
        $partes = [substr($t, 0, $seq[0][0])];
        foreach ($seq as $i => [$ini, $corpo]) {
            $partes[] = chr(ord('A') + $i);
            $partes[] = substr($t, $corpo, ($seq[$i + 1][0] ?? strlen($t)) - $corpo);
        }
        return $partes;
    }

    /** Texto-base: bloco longo que não é comando nem título (até 6.000 caracteres). */
    private static function base(string $t): string
    {
        $pars = array_filter(preg_split("/\n\s*\n/", $t), fn($p) => !preg_match('/julgue|^\s*(-- )?conhecimentos|^\s*provas? objetivas?|^\s*•/iu', $p));
        $txt = trim(implode("\n\n", $pars));
        return mb_strlen($txt) >= 300 ? mb_substr($txt, -6000) : '';
    }

    /**
     * Lê um gabarito. Dois formatos:
     *  - Cebraspe recente ("PROVA E GABARITO"): uma linha por item, "12 CORRETO | texto do item" (ERRADO, ANULADO);
     *  - tabela: linhas de números ("Item 1 2 3 ...") seguidas de linhas de respostas ("Gabarito C E X ..." ou "A D B ...").
     * Cada título (cargo, tipo, conhecimentos) abre uma seção. Respostas: A a E, C ou E (Certo/Errado) e X (anulada).
     * @return list<array{titulo:string, respostas:array<int,string>}>
     */
    public static function lerGabarito(string $texto): array
    {
        $texto = str_replace(["\r\n", "\r", "\f"], "\n", $texto);
        if (preg_match_all('/^\s*(\d{1,3})\s+(CORRETO|ERRADO|ANULADO)\b/mu', $texto, $m, PREG_SET_ORDER) >= self::MIN_QUESTOES) {
            $r = [];
            foreach ($m as [, $n, $v]) $r[(int)$n] ??= ['CORRETO' => 'C', 'ERRADO' => 'E', 'ANULADO' => 'X'][$v];
            preg_match('/^\s*(?:\d+\s+)?(CARGO[^\n]{0,150})$/mu', $texto, $t);
            preg_match('/--\s*(CONHECIMENTOS[^\n]{0,60}?)\s*--/u', $texto, $c);
            return [['titulo' => trim(($c[1] ?? '') . ' ' . ($t[1] ?? '')), 'respostas' => $r]];
        }
        $secoes = [];
        $titulo = '';
        $atual = [];
        $numeros = [];
        $fechar = function () use (&$secoes, &$atual, &$titulo) {
            if (count($atual) >= self::MIN_QUESTOES) $secoes[] = ['titulo' => $titulo, 'respostas' => $atual];
            $atual = [];
        };
        foreach (explode("\n", $texto) as $linha) {
            $l = trim((string)preg_replace('/[|;\t]+/u', ' ', $linha));
            if ($l === '') continue;
            $sem = trim((string)preg_replace('/^(itens?|item|quest(ão|ões|ao|oes)|n[ºo°]\.?)\s*/iu', '', $l));
            if (preg_match('/^\d{1,3}(\s+\d{1,3})*$/u', $sem)) {
                $numeros = array_map('intval', preg_split('/\s+/', $sem));
                continue;
            }
            $resp = trim((string)preg_replace('/^(gabarito|respostas?|alternativas?)\s*:?\s*/iu', '', $l));
            // "0" preenche as colunas que sobram na grade da Cebraspe a partir de 2025 ("81 ... 90 0 0 0" / "E ... C 0 0 0")
            if ($numeros && preg_match('/^((ANULADA|Anulada|[A-EX*#-]|0)(\s+|$))+$/u', $resp . ' ')) {
                $vals = preg_split('/\s+/', trim($resp));
                if (count($vals) === count($numeros)) {
                    foreach ($numeros as $i => $n) {
                        if ($n === 0 || $vals[$i] === '0') continue;
                        $atual[$n] = in_array($vals[$i], ['ANULADA', 'Anulada', '*', '#', '-'], true) ? 'X' : $vals[$i];
                    }
                    $numeros = [];
                    continue;
                }
            }
            // linha de título: abre seção nova se já havia respostas
            if (mb_strlen($l) <= 160 && !preg_match('/^\d/u', $l)) {
                if ($atual && isset($atual[1]) && $numeros === []) $fechar();
                if (preg_match('/cargo|tipo|conhecimentos|n[íi]vel|especialidade|[áa]rea|prova/iu', $l) || $titulo === '') $titulo = $l;
            }
        }
        $fechar();
        return $secoes ?: self::lerGabaritoPares($texto);
    }

    /**
     * Gabarito em pares "número - letra" na mesma linha ("1 - A 2 - D 3 - B", "46 - C | 47 - B", "28 - Anulada"),
     * como os da Cesgranrio. Uma seção nova começa quando volta um número que a seção já tem ou um menor que o
     * primeiro dela (outro gabarito ou outra prova); colunas lado a lado ("11 - E 21 - E") não reiniciam. A Cesgranrio publica os conhecimentos
     * básicos (1 a 30) uma vez e depois os específicos de cada prova (31 a 70): a seção que começa depois do 1
     * ganha também uma versão completa, com os números anteriores da última seção que começou no 1.
     * @return list<array{titulo:string, respostas:array<int,string>}>
     */
    public static function lerGabaritoPares(string $texto): array
    {
        $par = '/(\d{1,3})\s*[-–]\s*(ANULADA|ANULADO|Anulada|Anulado|[A-E])(?![\p{L}])/u';
        $secoes = [];
        $atual = null;
        $titulos = [];
        foreach (explode("\n", str_replace(["\r\n", "\r", "\f"], "\n", $texto)) as $linha) {
            $l = trim((string)preg_replace('/\s+/u', ' ', $linha));
            if ($l === '') continue;
            if (preg_match_all($par, $l, $m, PREG_SET_ORDER) && trim((string)preg_replace([$par, '/[|;,\s]+/u'], '', $l)) === '') {
                $primeiro = (int)$m[0][1];
                if ($atual === null || isset($atual['respostas'][$primeiro]) || $primeiro < min(array_keys($atual['respostas']))) {
                    if ($atual !== null) $secoes[] = $atual;
                    $t0 = mb_substr(implode(' ', $titulos), 0, 300);
                    $atual = ['titulo' => $t0, 'titulo0' => $t0, 'respostas' => []];
                } else {
                    // títulos no meio da seção: o nome da prova antes dos específicos vale para ela; as disciplinas, não
                    foreach ($titulos as $t) {
                        if (preg_match('/\bprovas?\b|\bcargos?\b|gabarito/iu', $t)) $atual['titulo'] = mb_substr($atual['titulo'] . ' ' . $t, 0, 300);
                    }
                }
                $titulos = [];
                foreach ($m as [, $n, $v]) $atual['respostas'][(int)$n] ??= mb_strlen($v) > 1 ? 'X' : $v;
                continue;
            }
            if (preg_match('/^\d/u', $l) || mb_strlen($l) > 160) continue;
            $titulos[] = $l;
        }
        if ($atual !== null) $secoes[] = $atual;
        $r = [];
        $base = null;
        foreach ($secoes as $s) {
            ksort($s['respostas']);
            $inicio = (int)array_key_first($s['respostas']);
            if ($inicio === 1) $base = $s;
            $r[] = ['titulo' => $s['titulo'], 'respostas' => $s['respostas']];
            if ($inicio > 1 && $base !== null && isset($base['respostas'][$inicio - 1])) {
                $antes = array_filter($base['respostas'], fn($n) => $n < $inicio, ARRAY_FILTER_USE_KEY);
                $r[] = ['titulo' => trim($base['titulo0'] . ' ' . $s['titulo']), 'respostas' => $antes + $s['respostas']];
            }
        }
        return array_values(array_filter($r, fn($s) => count($s['respostas']) >= self::MIN_QUESTOES));
    }

    /**
     * Escolhe, entre as seções de gabarito do mesmo concurso, a que corresponde ao caderno: precisa cobrir quase
     * todos os números do caderno, com o tipo certo de resposta; entre as que cobrem, a de rótulo mais parecido.
     * @param list<array{titulo:string, respostas:array<int,string>, rotulo:string}> $secoes ("rotulo" = descrição do arquivo de gabarito)
     * @return array<int,string>|null
     */
    public static function parearGabarito(string $rotuloCaderno, array $numeros, bool $certoErrado, array $secoes): ?array
    {
        $melhor = null;
        $nota = -1.0;
        $palavrasCaderno = self::palavrasRotulo($rotuloCaderno);
        foreach ($secoes as $s) {
            $r = $s['respostas'];
            $cobre = count(array_intersect($numeros, array_keys($r))) / max(1, count($numeros));
            if ($cobre < 0.9) continue;
            $letras = array_filter($r, fn($v) => $v !== 'X');
            $soCE = !array_filter($letras, fn($v) => !in_array($v, ['C', 'E'], true));
            if ($certoErrado !== $soCE) continue;
            $p = self::palavrasRotulo($s['rotulo'] . ' ' . $s['titulo']);
            $parecido = count(array_intersect($palavrasCaderno, $p)) / max(1, count(array_unique(array_merge($palavrasCaderno, $p))));
            $n = $parecido + ($cobre === 1.0 ? 0.05 : 0) - abs(count($r) - count($numeros)) / max(1, count($numeros)) * 0.2;
            if ($n > $nota) { $nota = $n; $melhor = $r; }
        }
        return $melhor;
    }

    /** Palavras que distinguem um caderno (cargo, número do cargo, tipo, básicos/específicos). @return list<string> */
    private static function palavrasRotulo(string $t): array
    {
        $t = RegrasConsultaAcervo::dobrar((string)preg_replace('/[-_–:\/]+/u', ' ', $t));
        $fora = ['de', 'da', 'do', 'das', 'dos', 'e', 'a', 'o', 'em', 'caderno', 'cadernos', 'prova', 'provas', 'gabarito', 'gabaritos', 'definitivo',
            'preliminar', 'oficial', 'objetiva', 'objetivas', 'conhecimentos', 'pdf', 'area', 'especialidade', 'tipo'];
        $r = [];
        foreach (preg_split('/[^a-z0-9]+/', $t, -1, PREG_SPLIT_NO_EMPTY) as $w) {
            if (in_array($w, $fora, true) || (strlen($w) < 3 && !ctype_digit($w))) continue;
            $r[] = $w;
        }
        // "cargo 2" e "tipo 1" viram uma palavra só, para não casar o cargo 2 com o 12
        if (preg_match_all('/(cargo|tipo)s?\s*(\d+)/', $t, $m)) foreach ($m[2] as $k => $n) $r[] = $m[1][$k] . $n;
        return array_values(array_unique($r));
    }

    /**
     * Posição, no primeiro parágrafo $p de um item, onde começa o que já pertence ao grupo seguinte, ou null. Exige um
     * "julgue os itens" no bloco do item ($bloco começa por $p) e um fim de frase antes dele, dentro de $p. Vale cortar
     * numa frase de abertura de comando ("No que se refere", "A respeito", "Considerando"...) ou no início de um caso
     * ("Um indivíduo de cinquenta anos...", "Uma paciente...") com ao menos 120 caracteres até o fim do parágrafo.
     */
    private static function comandoColado(string $p, string $bloco): ?int
    {
        if (!preg_match('/julgue\s+(os|o|as|a)\s+(itens|item|pr[óo]xim|seguint|subsequent)/iu', $bloco, $j, PREG_OFFSET_CAPTURE)) return null;
        $limite = min($j[0][1] + 1, strlen($p));   // + 1: o fim de frase logo antes de "Julgue" precisa ver a maiúscula
        preg_match_all('/[\.\?!]["”»)]?\s+(?=\p{Lu})/u', substr($p, 0, $limite), $f, PREG_OFFSET_CAPTURE);
        $cortes = array_map(fn($x) => $x[1] + strlen($x[0]), $f[0]);
        $abertura = '/^(no que se refere|no que concerne|no que diz respeito|no tocante|a respeito|a prop[óo]sito|acerca|com rela[çc][ãa]o|em rela[çc][ãa]o|com refer[êe]ncia|considerando|tendo em vista|julgue|com base n|de acordo com|segundo|sobre|quanto|[àa] luz|nesse contexto|em se tratando)/iu';
        $caso = '/^(um|uma|determinad[oa]|certo|certa|paciente|homem|mulher|crian[çc]a|gestante|rec[ée]m|em um|em uma|durante)\b/iu';
        $fim = strlen($p);
        foreach (array_reverse($cortes) as $k => $c) {
            if (preg_match($abertura, mb_strcut($p, $c, 40))) {
                $fim = $c;
                // "A propósito desse assunto, julgue": a frase anterior apresenta o assunto e vai junto
                $ant = array_values(array_filter($cortes, fn($x) => $x < $c));
                if ($ant && preg_match('/\b(d|n)?(ess|est)[ea]s? (assunto|tema|contexto|cen[áa]rio|situa[çc][ãa]o)/iu', substr($p, $c, $j[0][1] - $c))) $fim = end($ant);
                break;
            }
        }
        // um caso descrito antes do comando ("Um indivíduo... Considerando esse quadro, julgue") vai junto com ele
        foreach ($cortes as $c) {
            if ($c < $fim && preg_match($caso, mb_strcut($p, $c, 40)) && $fim - $c >= 120) return $c;
        }
        return $fim < strlen($p) ? $fim : null;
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

    /** Minúsculas, sem acentos, só letras, números e espaços simples (para comparar textos). */
    public static function dobrarTexto(string $t): string
    {
        return trim((string)preg_replace('/\s+/u', ' ', (string)preg_replace('/[^\p{L}\p{N}]+/u', ' ', RegrasConsultaAcervo::dobrar($t))));
    }

    /**
     * Distribui as vagas de um caderno entre os assuntos, na proporção do peso de cada um (o que a banca mais cobra),
     * com pelo menos uma questão para cada assunto que tem candidatas, enquanto houver vagas.
     * @param array<string,float> $pesos assunto => peso
     * @param array<string,int> $disponiveis assunto => candidatas
     * @return array<string,int> assunto => vagas
     */
    public static function cotas(int $n, array $pesos, array $disponiveis): array
    {
        $ass = array_keys(array_filter($disponiveis));
        if (!$ass || $n <= 0) return [];
        usort($ass, fn($a, $b) => ($pesos[$b] ?? 0) <=> ($pesos[$a] ?? 0) ?: strcmp($a, $b));
        $soma = array_sum(array_map(fn($a) => $pesos[$a] ?? 0, $ass)) ?: count($ass);
        $cota = [];
        foreach ($ass as $a) $cota[$a] = min($disponiveis[$a], (int)floor($n * (($pesos[$a] ?? 0) ?: ($soma === count($ass) ? 1 : 0)) / $soma));
        // sobra: um para cada assunto ainda sem vaga, depois para os de maior peso
        $sobra = $n - array_sum($cota);
        foreach ($ass as $a) { if ($sobra <= 0) break; if ($cota[$a] === 0 && $disponiveis[$a] > 0) { $cota[$a]++; $sobra--; } }
        while ($sobra > 0) {
            $deu = false;
            foreach ($ass as $a) { if ($sobra <= 0) break; if ($cota[$a] < $disponiveis[$a]) { $cota[$a]++; $sobra--; $deu = true; } }
            if (!$deu) break;
        }
        return array_filter($cota);
    }

    public static function hierarquia(): array
    {
        return self::taxonomia()[2] ?? [];
    }

    public static function aliases(string $disciplina): array
    {
        return self::taxonomia()[3][$disciplina] ?? [];
    }

    /**
     * Regras de roteamento do roteiro de classificação (PD0021), enviadas em todo pedido de classificação.
     * Ajustes vêm da revisão diária das classificações do Haiku pelo Opus, sempre aprovados pelo Diego.
     */
    public const REGRAS_CLASSIFICACAO = "Regras:\n"
        . "- Classifique pelo que a questão cobra como um todo, não por uma palavra solta ou pelo tema de uma alternativa.\n"
        . "- Assunto: escolha a folha mais defensável da lista; quando duas servirem, prefira a mais específica.\n"
        . "- Antes de deixar o assunto \"\", confira todas as folhas da disciplina; deixe \"\" só quando nenhuma servir.\n"
        . "- Legislação: classifique pelo ramo jurídico do conteúdo (tributário, constitucional, administrativo, penal etc.); "
        . "use leg só para norma exclusiva de um órgão (regimento, estatuto ou lei orgânica dele).\n"
        . "- Redes de computadores em red; segurança da informação em sgi; gerenciamento de projetos em agr.\n"
        . "- Matemática básica (operações, porcentagem, proporção, juros, problemas aritméticos) em mat; rlm só para lógica formal e raciocínio lógico.\n"
        . "- Português, inglês e espanhol: pelo que o comando pede (gramática, interpretação de informação explícita, inferência).\n"
        . "- Saúde: SUS, políticas e vigilância em sus; conteúdo clínico na disciplina da profissão.\n"
        . "- Conduta do técnico de enfermagem ou do enfermeiro em enf, mesmo quando a questão cita um fármaco.\n"
        . "- Questão sobre um estado ou município (história, geografia, clima, economia ou cultura locais) em rgl.\n";

    /** Pedido à IA para um grupo de questões (já separadas). */
    public static function prompt(string $banca, array $questoes, array $provaveis = []): string
    {
        $disciplinas = self::disciplinas();
        $disc = implode('; ', array_map(fn($k, $v) => "$k=$v", array_keys($disciplinas), $disciplinas));
        $ass = '';
        $catalogo = self::assuntos();
        $selecionadas = $provaveis ?: (count($catalogo) <= 3 ? array_keys($catalogo) : []);
        $hierarquia = self::hierarquia();
        foreach (array_slice($selecionadas, 0, 3) as $d) {
            $lista = array_filter($catalogo[$d] ?? [], fn($k) => $hierarquia[$d][$k]['elegivel'] ?? true, ARRAY_FILTER_USE_KEY);
            if ($lista) $ass .= "\n" . $disciplinas[$d] . ': ' . implode('; ', array_map(fn($k, $v) => "$k=$v", array_keys($lista), $lista));
        }
        $linhas = [];
        $ultimo = null;
        foreach ($questoes as $q) {
            if ($q['contexto'] !== '' && $q['contexto'] !== $ultimo) {
                $linhas[] = '[contexto: ' . self::trechoClassificacao($q['contexto'], 400) . ']';
                $ultimo = $q['contexto'];
            }
            $linhas[] = $q['n'] . ') ' . self::trechoClassificacao($q['texto'], self::MAX_CARACTERES);
        }
        return "Classifique cada questão de concurso público brasileiro (banca $banca) por disciplina e, quando houver lista, por assunto. "
            . "Use o contexto (comando ou título da seção) quando o texto da questão sozinho não bastar.\n"
            . self::REGRAS_CLASSIFICACAO
            . "Códigos de disciplina: $disc.\nCódigos de assunto (só para estas disciplinas; nas demais use \"\"):$ass\n"
            . 'Responda SOMENTE com JSON válido, um objeto por questão, sem comentários: [{"n":1,"d":"por","a":"p01"}]' . "\n\nQuestões:\n"
            . implode("\n", $linhas);
    }

    /** Conserva a introdução e a parte final, onde costuma aparecer o comando da questão. */
    private static function trechoClassificacao(string $texto, int $limite): string
    {
        if (mb_strlen($texto) <= $limite) return $texto;
        $marcador = ' […] ';
        $inicio = intdiv($limite - mb_strlen($marcador), 2);
        $fim = $limite - $inicio - mb_strlen($marcador);
        return mb_substr($texto, 0, $inicio) . $marcador . mb_substr($texto, -$fim);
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
            if (!isset($validos[$n]) || !isset(self::disciplinas()[$d])) continue;
            $a = (string)($x['a'] ?? '');
            [$d, $a] = self::taxonomia()[3][$d][$a] ?? [$d, $a];
            $r[$n] = ['disciplina' => $d, 'assunto' => isset(self::assuntos()[$d][$a]) ? $a : null];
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
