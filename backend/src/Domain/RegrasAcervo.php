<?php
declare(strict_types=1);

namespace DizTudo\Domain;

/** Regras do acervo de provas: tipo de cada arquivo pela descrição oficial e endereço do arquivo no site da banca. */
final class RegrasAcervo
{
    public const TIPOS_EXTRAIR = ['prova_objetiva', 'gabarito_definitivo', 'gabarito_preliminar', 'edital_abertura', 'edital_retificacao', 'gabarito'];
    /** Editais que não interessam ao estudo e costumam trazer dados pessoais de candidatos: só ficam no catálogo. */
    public const TIPOS_SO_CATALOGO = ['edital_outro', 'prova_outro_tipo'];   // outros tipos (2, 3, 4...) da FGV repetem a prova do tipo 1
    /** Bancas cujas provas vêm do agregador Estude Grátis (a tag do agregador é o nome da banca, salvo TAGS_AGREGADOR). */
    public const AGREGADOR = ['fcc', 'vunesp', 'funrio', 'consulplan', 'cesgranrio', 'ibfc', 'iades', 'aocp', 'idecan', 'ibgp', 'fundatec', 'ufg'];
    public const BANCAS = ['cebraspe', 'fgv', 'quadrix', 'fcc', 'vunesp', 'funrio', 'consulplan', 'cesgranrio', 'ibfc',
        'iades', 'aocp', 'idecan', 'ibgp', 'fundatec', 'ufg'];
    /**
     * Tags da banca no agregador, quando diferem do nome: as provas antigas da Cebraspe estão como "cespe"; as do Centro
     * de Seleção da UFG, como "cs-ufg" e "ufg" (as duas são lidas; a mesma prova não entra duas vezes).
     */
    public const TAGS_AGREGADOR = ['cebraspe' => ['cespe'], 'ufg' => ['cs-ufg', 'ufg']];
    /**
     * Último ano buscado no agregador, para bancas cujo site oficial cobre os concursos recentes: evita o mesmo concurso
     * duas vezes (o que inflaria as questões "repetidas"). O site da Cebraspe lista os concursos a partir de 2015.
     */
    public const AGREGADOR_ATE_ANO = ['cebraspe' => 2014, 'iades' => 2019, 'ibgp' => 2019, 'aocp' => 2019, 'fundatec' => 2019];
    /** Primeiro ano lido no site oficial das bancas que também vêm do agregador (o agregador cobre até o ano anterior). */
    public const OFICIAL_DESDE_ANO = ['iades' => 2020, 'ibgp' => 2020, 'aocp' => 2020, 'fundatec' => 2020, 'fcc' => 2020];
    // FCC: o site oficial não publica os cadernos, então o agregador segue sem corte (é a única fonte das provas); o site entra
    // com os concursos de 2020 em diante (editais, resultados e os "editais dos gabaritos"), sem provas para repetir.

    /** @return list<string> */
    public static function tagsAgregador(string $banca): array
    {
        return self::TAGS_AGREGADOR[$banca] ?? [$banca];
    }

    /** O concurso do agregador entra no acervo? (fora do intervalo que o site oficial da banca já cobre) */
    public static function aceitaDoAgregador(string $banca, ?int $ano): bool
    {
        $ate = self::AGREGADOR_ATE_ANO[$banca] ?? null;
        return $ate === null || ($ano !== null && $ano > 0 && $ano <= $ate);
    }

    /** Tipos aceitos (lista fechada também no banco) e a categoria de cada um: edital, prova, gabarito ou outro. */
    public const CATEGORIAS = [
        'edital_abertura' => 'edital', 'edital_retificacao' => 'edital', 'edital_outro' => 'edital',
        'prova_objetiva' => 'prova', 'prova_outro_tipo' => 'prova', 'discursiva' => 'prova',
        'gabarito' => 'gabarito', 'gabarito_preliminar' => 'gabarito', 'gabarito_definitivo' => 'gabarito', 'padrao_resposta' => 'gabarito',
        'outro' => 'outro',
    ];

    /** Mesma regra de diztudo.categoria_arquivo() (migração 013). */
    public static function categoria(?string $tipo): string
    {
        return self::CATEGORIAS[(string)$tipo] ?? 'outro';
    }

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

    /**
     * Tipo de um arquivo da lista de editais do Cebraspe. Além do edital de abertura, valem como retificação (PDF e texto
     * guardados) as publicações que completam ou alteram o edital de abertura: retificações do Edital nº 1 ou do seu
     * cronograma e conteúdo (a descrição do Cebraspe quase nunca diz "abertura") e as que mudam ou informam a data das provas
     * (complementoDoEdital). Retificações de resultados, convocações e listas continuam só no catálogo.
     */
    public static function tipoEdital(string $descricao): string
    {
        $d = mb_strtoupper($descricao);
        if (preg_match('/\bABERTURA\b/u', $d) && !preg_match('/REABERTURA|COMUNICADO/u', $d)) {
            return preg_match('/RETIFICA/u', $d) ? 'edital_retificacao' : 'edital_abertura';
        }
        if (self::complementoDoEdital($d)) return 'edital_retificacao';
        if (preg_match('/RETIFICA|ERRATA/u', $d) && !preg_match(self::NAO_NORMATIVO, $d)
            && (preg_match('/EDITAL N[ºO°.]*\s*0?1\b|EDITAL DE ABERTURA|EDITAL NORMATIVO|CRONOGRAMA|CONTE[ÚU]DO|DISCIPLINA/u', $d)
                || preg_match('/^[^–-]*[–-]\s*(RETIFICA[ÇC](ÃO|ÕES)|ERRATA)\s*([–-]\s*(TXT|EM VLIBRAS|VLIBRAS))?\s*$/u', $d))) return 'edital_retificacao';
        return 'edital_outro';
    }

    /** Publicações sobre resultados, candidatos e etapas posteriores: dados pessoais e nada do edital normativo. */
    private const NAO_NORMATIVO = '/RESULTADO|CONVOCA|RELA[ÇC][ÃA]O D|LISTA|GABARITO|NOME|CANDIDAT|SUB JUDICE|RECURSO|DEFERID|EXCLUS|CHAMADA|MATR[ÍI]CULA|COMISS/u';

    /**
     * Publicação que muda ou informa a data das provas (alteração de data, remarcação, adiamento, nova data, alteração do
     * cronograma, "Informações sobre as provas"): completa o edital de abertura e vale como retificação, para a data da
     * prova ser lida sem consulta externa. Datas de outras etapas (TAF, oral, títulos, perícia, inscrição) ficam de fora.
     * Vale para todas as bancas; a mesma regra está na migração 046.
     */
    public static function complementoDoEdital(string $descricao): bool
    {
        $d = mb_strtoupper($descricao);
        if (preg_match(self::NAO_NORMATIVO, $d)) return false;
        if (preg_match('/INFORMA[ÇC][ÕO]ES (SOBRE |D[AO]S? )?(A )?(APLICA[ÇC][ÃA]O D[AO]S? |REALIZA[ÇC][ÃA]O D[AO]S? )?PROVAS?\b/u', $d)) return true;
        if (!preg_match('/(ALTERA[ÇC][ÃA]O|RETIFICA[ÇC][ÃA]O|NOVAS?) D[AEO]S? DATAS?|REMARCA|ADIAMENTO|NOVAS? DATAS?|ALTERA[ÇC][ÃA]O DO CRONOGRAMA/u', $d)) return false;
        if (preg_match('/INSCRI|ISEN[ÇC]|PAGAMENTO|TAXA|\bTAF\b|APTID|ORAL|PR[ÁA]TICA|T[ÍI]TULOS|HETEROIDENT|PER[ÍI]CIA|LINK|AGENDAMENTO/u', $d)) return false;
        return (bool)preg_match('/PROVAS? OBJETIVA|APLICA[ÇC][ÃA]O D[AO]S? PROVAS?|PROVAS? DISCURSIVA|CRONOGRAMA|EDITAL N[ºO°.]*\s*0?1\b|EDITAL DE ABERTURA|DO CONCURSO/u', $d)
            || preg_match('/^[^–-]*[–-]\s*(ALTERA[ÇC][ÃA]O|RETIFICA[ÇC][ÃA]O) D[AE]S? DATAS?\s*$/u', $d);
    }

    public static function statusInicial(string $tipo, string $nomeArquivo = 'a.pdf'): array
    {
        // vídeos e outros formatos ficam só no catálogo; a exceção é o ZIP de cadernos de prova (a Quadrix publica assim)
        $zipDeProva = $tipo === 'prova_objetiva' && preg_match('/\.zip$/i', $nomeArquivo);
        if (!$zipDeProva && !preg_match('/\.pdf$/i', $nomeArquivo)) return ['status' => 'ignorado', 'pdf_status' => 'ignorado'];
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
            || (($u['host'] ?? '') === 'www.estudegratis.com.br' && str_starts_with($u['path'] ?? '', '/images/provas/'))
            || (in_array($u['host'] ?? '', ['anexos-r2.selecao.net.br', 'anexos.cdn.selecao.net.br'], true) && str_starts_with($u['path'] ?? '', '/uploads/'))
            || (in_array($u['host'] ?? '', ['www.iades.com.br', 'iades.com.br'], true) && str_starts_with($u['path'] ?? '', '/inscricao/upload/'))
            || (in_array($u['host'] ?? '', ['www.concursosfcc.com.br', 'concursosfcc.com.br'], true) && preg_match('#^/concursos/[a-z0-9]+/[^?\#]+\.pdf$#i', $u['path'] ?? ''))
            || ((bool)preg_match('/^arquivos\d*\.ibgpconcursos\.com\.br$/', $u['host'] ?? '') && str_starts_with($u['path'] ?? '', '/site/anexos/'))
            || (($u['host'] ?? '') === 'arquivos-site.institutoaocp.org.br' && preg_match('/\.pdf$/i', $u['path'] ?? ''))
            || (($u['host'] ?? '') === 'concursos-publicacoes.s3.amazonaws.com' && preg_match('#^/\d+/publico/[^?]+\.pdf$#i', $u['path'] ?? ''))
            || (($u['host'] ?? '') === 'www.fundatec.org.br' && ($u['path'] ?? '') === '/portal/concursos/provas_anteriores_action.php' && str_starts_with($u['fragment'] ?? '', 'nome_prova='))
            || (($u['host'] ?? '') === 'concursos.cesgranrio.org.br' && str_starts_with($u['path'] ?? '', '/media/') && preg_match('/\.pdf$/i', $u['path'] ?? ''));
    }

    /**
     * Tipo de um anexo do site da Quadrix pelo rótulo ("Gabarito definitivo (prova objetiva) 26/08/2026",
     * "Provas aplicadas 03/08/2026", "Edital nº 1 (abertura) 18/05/2026"). Resultados, convocações e listas com dados
     * de candidatos ficam só no catálogo.
     */
    public static function tipoQuadrix(string $rotulo): string
    {
        $r = mb_strtoupper($rotulo);
        if (self::complementoDoEdital($r)) return 'edital_retificacao';
        if (preg_match('/RESULTADO|RELA[ÇC][ÃA]O|CONVOCA|AN[ÁA]LISE DE RECURSO|HOMOLOGA|CLASSIFICA|COMUNICADO|CURR[ÍI]CULO|CRIT[ÉE]RIOS|LOCA(L|IS) DE PROVA|INSCRI/u', $r)) return 'edital_outro';
        if (str_starts_with($r, 'PROVAS APLICADAS') || preg_match('/^(PROVA|CADERNO)S? (OBJETIVA|APLICADA)/u', $r)) return 'prova_objetiva';
        if (str_contains($r, 'PADR') && str_contains($r, 'RESPOSTA')) return 'padrao_resposta';
        if (str_contains($r, 'GABARITO')) return str_contains($r, 'DEFINITIV') ? 'gabarito_definitivo' : 'gabarito_preliminar';
        if (preg_match('/^EDITAL\b/u', $r)) {
            if (str_contains($r, 'ABERTURA') && !str_contains($r, 'REABERTURA')) return 'edital_abertura';   // inclui o consolidado
            if (str_contains($r, 'RETIFICA')) return 'edital_retificacao';
        }
        return 'edital_outro';
    }

    /**
     * Tipo de um PDF do portal da Cesgranrio, pelo título da publicação ("PROVAS", "GABARITO FINAL", "EDITAL Nº 01/2026")
     * e pelo texto do link ("PROVA 3 - ENGENHEIRO CIVIL", "Acesse aqui"). Resultados, listagens, convocações e consultas
     * ficam só no catálogo, por trazerem dados de candidatos.
     */
    public static function tipoCesgranrio(string $titulo, string $rotulo): string
    {
        $t = mb_strtoupper($titulo);
        $r = mb_strtoupper($rotulo);
        if (self::complementoDoEdital($t . ' – ' . $r)) return 'edital_retificacao';
        if (preg_match('/RESULTADO|LISTAGEM|LISTA |CONVOCA|CONSULTA|INSCRITOS|HETEROIDENT|COMISS[ÃA]O|CRONOGRAMA|RECURSO|ISEN[ÇC][ÃA]O|SORTEIO|DOU\b|DOE\b|TAC\b|APOSTILA|COMUNICADO/u', $t)
            && !preg_match('/^GABARITOS? (AP[ÓO]S|P[ÓO]S)/u', $t)) return 'edital_outro';
        if (str_contains($t . ' ' . $r, 'PADR') && str_contains($t . ' ' . $r, 'RESPOSTA')) return 'padrao_resposta';
        if (preg_match('/^PROVA\s*\d|^PROVAS?\b/u', $r) && !str_contains($r, 'GABARITO')) return str_contains($r, 'DISCURSIVA') ? 'discursiva' : 'prova_objetiva';
        if (str_contains($r, 'GABARITO') || str_contains($t, 'GABARITO')) {
            $tudo = $t . ' ' . $r;
            return preg_match('/FINAL|DEFINITIV|AP[ÓO]S RECURSO|P[ÓO]S.RECURSO/u', $tudo) ? 'gabarito_definitivo' : 'gabarito_preliminar';
        }
        if (preg_match('/^PROVAS\b/u', $t)) return str_contains($t . ' ' . $r, 'DISCURSIVA') ? 'discursiva' : 'prova_objetiva';
        if (preg_match('/RETIFICA/u', $t . ' ' . $r)) return 'edital_retificacao';
        if (preg_match('/^(EDITAL|ACESSO AOS EDITAIS)/u', $t) && !preg_match('/PRORROGA/u', $t)) return 'edital_abertura';
        return 'edital_outro';
    }

    /**
     * Tipo de um anexo do portal do IBFC (ibfc.selecao.net.br, mesma plataforma da Quadrix), pelo rótulo: "Caderno de
     * Questões", "Gabarito Preliminar", "Gabarito Pós Recurso", "Edital de Abertura nº 02 - Retificado", "Retificação nº 01".
     */
    public static function tipoIbfc(string $rotulo): string
    {
        $r = mb_strtoupper($rotulo);
        if (self::complementoDoEdital($r)) return 'edital_retificacao';
        if (str_contains($r, 'GABARITO')) {
            if (preg_match('/RESULTADO D(O|OS) RECURSO|RECURSO CONTRA/u', $r)) return 'edital_outro';
            return preg_match('/P[ÓO]S.RECURSO|AP[ÓO]S RECURSO|DEFINITIV|OFICIAL|FINAL/u', $r) ? 'gabarito_definitivo' : 'gabarito_preliminar';
        }
        if (preg_match('/RESULTADO|RELA[ÇC][ÃA]O|CONVOCA|RECURSO|HOMOLOGA|CLASSIFICA|COMUNICADO|CRONOGRAMA|LOCA(L|IS) D|INSCRI|VISTA|FOLHA DE RESPOSTA|ESPELHO|CART[ÃA]O|FORMUL[ÁA]RIO|ATO\b|SUB JUDICE/u', $r)) return 'edital_outro';
        if (preg_match('/CADERNO|PROVAS? APLICADA|^PROVAS? OBJETIVA/u', $r)) return str_contains($r, 'DISCURSIVA') ? 'discursiva' : 'prova_objetiva';
        if (str_contains($r, 'PADR') && str_contains($r, 'RESPOSTA')) return 'padrao_resposta';
        if (str_contains($r, 'RETIFICA') && !str_contains($r, 'ABERTURA')) return 'edital_retificacao';
        if (preg_match('/^EDITAL/u', $r) && str_contains($r, 'ABERTURA')) return 'edital_abertura';
        return 'edital_outro';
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
        if (self::complementoDoEdital($r)) return 'edital_retificacao';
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

    /**
     * Tipo de um arquivo do site do IADES pelo rótulo ("Prova objetiva aplicada em 17/05", "Gabarito definitivo da prova
     * objetiva", "Edital nº 12, de 11 de novembro de 2026", "Retificação do Edital nº 1"). Resultados, convocações, comunicados e
     * formulários ficam só no catálogo. O edital de abertura é decidido depois (o normativo mais antigo do concurso).
     */
    public static function tipoIades(string $rotulo): string
    {
        $r = mb_strtoupper($rotulo);
        if (self::complementoDoEdital($r)) return 'edital_retificacao';
        if (preg_match('/RESULTADO|RELA[ÇC][ÃA]O|CONVOCA|COMUNICADO|HOMOLOGA|CLASSIFICA|FORMUL[ÁA]RIO|LOCA(L|IS) D|GRADE|REGULAMENTO|INSTRU[ÇC]|DISCIPLINAS|AULA|INSCRI|ISEN[ÇC]|ATENDIMENTO|CRONOGRAMA|EXTRATO|DI[ÁA]RIO OFICIAL|RECURSO/u', $r)) return 'edital_outro';
        if (str_contains($r, 'PADR') && str_contains($r, 'RESPOSTA')) return 'padrao_resposta';
        if (str_contains($r, 'GABARITO')) return preg_match('/DEFINITIV|FINAL|AP[ÓO]S RECURSO/u', $r) ? 'gabarito_definitivo' : 'gabarito_preliminar';
        if (preg_match('/\bPROVAS?\b|CADERNO/u', $r)) return preg_match('/DISCURSIVA|REDA[ÇC][ÃA]O/u', $r) ? 'discursiva' : 'prova_objetiva';
        if (preg_match('/RETIFICA/u', $r) && str_contains($r, 'EDITAL')) return 'edital_retificacao';
        return 'edital_outro';
    }

    /**
     * Tipo de um arquivo do site da FCC pelo rótulo do link e pelo nome do arquivo ("semef125_edital_de_abertura_atualizado...",
     * "edital_n0_02_retificacao", "edital_dos_gabaritos_prova_objetiva", "abgfg126_edital_n0_05_concovacao_provas..."). O
     * relatório de alterações de gabarito fica como "outro" (o PDF é guardado, sem extração); resultados, convocações, listas
     * de candidatos e afins ficam só no catálogo.
     */
    public static function tipoFcc(string $rotulo, string $nomeArquivo = ''): string
    {
        $t = mb_strtoupper($rotulo . ' ' . str_replace(['_', '-'], ' ', (string)preg_replace('/\.pdf$/i', '', $nomeArquivo)));
        $t = strtr($t, ['Ç' => 'C', 'Ã' => 'A', 'Á' => 'A', 'Â' => 'A', 'É' => 'E', 'Ê' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Õ' => 'O', 'Ô' => 'O', 'Ú' => 'U']);
        if (self::complementoDoEdital($t)) return 'edital_retificacao';
        if (preg_match('/RELATORIO|ALTERA[CO]\w* (DE |DOS? )?GABARIT|ATRIBUI\w* (DE |DOS? )?(QUEST|GABARIT)/', $t)) return 'outro';
        $resto = '/RESULT|CONVOCA|CONCOVA|CLASSIFICA|HOMOLOGA|APROVADOS|LOCA(L|IS) D|CONDIC|VAGAS RESERV|DEFICI|ISENC|ESTATISTICA|SORTEIO|AUDICAO'
            . '|RECURSO|JUSTIFICATIVA|SUB JUDICE|CRONOGRAMA|EXAMINADORA|NOTAS|DESEMPATE|COMUNICADO|PERICIA|HETEROIDENT|NOMEA|VISTA|LISTA|HABILITAD|REGRAS|MATERIA(L|IS) DE CONSULTA|TITULOS/';
        if (preg_match('/PADRAO (DE |DAS? )?RESPOSTA|ESPELHO (DE |DA |DAS )?(RESPOSTA|CORRECAO|PROVA)/', $t) && !preg_match($resto, $t)) return 'padrao_resposta';
        // "Divulgação das Provas e Gabaritos" só avisa quando o caderno e o gabarito entram no site (durante o prazo de recurso)
        if (preg_match('/DIVULGA\w* (DAS |DOS )?PROVAS E (DOS )?GABARITOS/', $t)) return 'edital_outro';
        if (str_contains($t, 'GABARIT') && !preg_match($resto, $t)) return preg_match('/DEFINITIV|FINAL|APOS (OS )?RECURSO/', $t) ? 'gabarito_definitivo' : 'gabarito_preliminar';
        if (preg_match('/\bCADERNOS?\b|\bPROVAS? (OBJETIVAS?|APLICADAS?|DISCURSIVAS?)\b/', $t) && !preg_match('/^\S*\s*EDITAL\b/', $t) && !preg_match($resto, $t)) {
            return preg_match('/DISCURSIVA|REDACAO/', $t) ? 'discursiva' : 'prova_objetiva';
        }
        if (preg_match('/\bABERTURA\b/', $t) && !preg_match('/REABERTURA|RESULTADO|CONVOCA|COMUNICADO|ISENC|LOCA(L|IS) D/', $t)) {
            return preg_match('/RETIFICA/', $t) ? 'edital_retificacao' : 'edital_abertura';
        }
        if (preg_match('/RETIFICA/', $t) && !preg_match($resto, $t)) return 'edital_retificacao';
        return 'edital_outro';
    }

    /** Edital normativo do IADES ("Edital nº 12, de 11/11/2026", "Edital Normativo"), candidato a edital de abertura. */
    public static function editalNormativoIades(string $rotulo): bool
    {
        $r = mb_strtoupper($rotulo);
        return (bool)preg_match('/^(EDITAL|EDIAL)\b/u', $r) && !preg_match('/RETIFICA|RESULTADO|CONVOCA|EXTRATO|COMPLEMENTAR/u', $r);
    }

    /** Concurso do site oficial entra no acervo? (os anos anteriores vêm do agregador) */
    public static function aceitaDoOficial(string $banca, ?int $ano): bool
    {
        $desde = self::OFICIAL_DESDE_ANO[$banca] ?? null;
        return $desde === null || $ano === null || $ano >= $desde;
    }

    /**
     * Tipo de um arquivo do site do IBGP pela seção da página (EDITAL, PROVAS, GABARITO, COMUNICADOS...) e pelo rótulo ou
     * nome do arquivo. Fora das seções de edital, provas e gabaritos, tudo fica só no catálogo (resultados, convocações...).
     */
    public static function tipoIbgp(string $secao, string $rotulo): string
    {
        $s = mb_strtoupper($secao);
        $r = mb_strtoupper($rotulo);
        if (str_starts_with($s, 'PROVA')) return preg_match('/DISCURSIVA|REDA[ÇC][ÃA]O/u', $r) ? 'discursiva' : 'prova_objetiva';
        if (str_starts_with($s, 'GABARITO')) {
            if (preg_match('/CHAVE DE CORRE|RESPOSTA|PADR[ÃA]O/u', $r)) return 'padrao_resposta';
            return preg_match('/DEFINITIV|AP[ÓO]S RECURSO|FINAL/u', $r) ? 'gabarito_definitivo' : 'gabarito_preliminar';
        }
        if (self::complementoDoEdital($r)) return 'edital_retificacao';
        if ($s === 'EDITAL') {
            if (preg_match('/RETIFICA/u', $r) && !preg_match('/^\S*\s*ANEXO/u', $r)) return 'edital_retificacao';
            if (preg_match('/EDITAL/u', $r) && !preg_match('/ANEXO|RESULTADO|CONVOCA/u', $r)) return 'edital_abertura';
        }
        return 'edital_outro';
    }

    /**
     * Tipo de uma publicação do Instituto AOCP pelo rótulo ("Edital de Abertura nº 01/2026", "Gabarito Preliminar da Prova
     * Objetiva", "Caderno de Questões - Cargo X", "Edital de Retificação nº 02"). Anexos, resultados, convocações e
     * listas ficam só no catálogo.
     */
    public static function tipoAocp(string $rotulo): string
    {
        $r = mb_strtoupper($rotulo);
        if (self::complementoDoEdital($r)) return 'edital_retificacao';
        if (str_contains($r, 'GABARITO') && !preg_match('/RESULTADO|RECURSO CONTRA|RESPOSTA AOS? RECURSO/u', $r)) {
            return preg_match('/DEFINITIV|FINAL|AP[ÓO]S RECURSO|P[ÓO]S.RECURSO|OFICIAL/u', $r) ? 'gabarito_definitivo' : 'gabarito_preliminar';
        }
        if (preg_match('/^ANEXO|RESULTADO|CONVOCA|HOMOLOGA|CLASSIFICA|COMUNICADO|AVISO|RELA[ÇC][ÃA]O|LOCA(L|IS) D|INSCRI|ISEN[ÇC]|T[ÍI]TULOS|HETEROIDENT|PER[ÍI]CIA|PR[ÁA]TICA|APTID[ÃA]O|CRONOGRAMA|RECURSO|NOMEA|PRORROGA|SUSPENS|CANCELA/u', $r)) return 'edital_outro';
        if (str_contains($r, 'PADR') && str_contains($r, 'RESPOSTA')) return 'padrao_resposta';
        if (preg_match('/\bPROVAS?\b|CADERNO/u', $r)) return preg_match('/DISCURSIVA|REDA[ÇC][ÃA]O/u', $r) ? 'discursiva' : 'prova_objetiva';
        if (str_contains($r, 'EDITAL')) {
            if (preg_match('/RETIFICA/u', $r)) return 'edital_retificacao';
            if (preg_match('/ABERTURA|NORMATIVO/u', $r)) return 'edital_abertura';
        }
        if (preg_match('/^RETIFICA/u', $r)) return 'edital_retificacao';
        return 'edital_outro';
    }

    /**
     * Tipo de uma publicação da Fundatec ("Edital de Abertura - Primeira Versão Publicada", "Edital nº 102/2026 - Retificação do
     * Edital de Abertura", "Edital Nº 126/2026 – Divulgação do Gabarito Preliminar", "... Gabarito Definitivo e Justificativas").
     * As provas vêm da página de provas anteriores. Formulários, homologações, notas e resultados ficam só no catálogo.
     */
    public static function tipoFundatec(string $rotulo): string
    {
        $r = mb_strtoupper($rotulo);
        if (self::complementoDoEdital($r)) return 'edital_retificacao';
        if (preg_match('/FORMUL[ÁA]RIO|CONSULTA|DENSIDADE|NOMINATA|AVISO/u', $r)) return 'edital_outro';
        if (str_contains($r, 'GABARITO') && !preg_match('/RECURSO CONTRA/u', $r)) return preg_match('/DEFINITIV|FINAL|AP[ÓO]S RECURSO/u', $r) ? 'gabarito_definitivo' : 'gabarito_preliminar';
        if (str_contains($r, 'PADR') && str_contains($r, 'RESPOSTA')) return 'padrao_resposta';
        if (preg_match('/RETIFICA[ÇC][ÃA]O DO EDITAL DE ABERTURA|RETIFICA.*ABERTURA/u', $r)) return 'edital_retificacao';
        if (preg_match('/^EDITAL DE ABERTURA|EDITAL DE ABERTURA (CONSOLIDADO|-)/u', $r) && !preg_match('/RESULTADO|HOMOLOGA|IMPUGNA/u', $r)) return 'edital_abertura';
        return 'edital_outro';
    }
}
