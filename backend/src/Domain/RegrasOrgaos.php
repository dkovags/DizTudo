<?php
declare(strict_types=1);

namespace DizTudo\Domain;

/**
 * Órgão e cargos de cada concurso do catálogo, lidos do nome que cada fonte dá ao concurso, e o cargo de um caderno.
 * Formatos conhecidos:
 *  - Estude Grátis (FCC, Cesgranrio, Vunesp, Funrio, IBFC): "BANCA - 2014 - TRF - 3ª REGIÃO - Analista Judiciário - Contadoria"
 *    (um concurso por cargo: órgão no começo, cargo no resto);
 *  - cargo antes do órgão, com o ano no fim: "Arquivista - Câmara de Belo Horizonte - MG - 2018";
 *  - FGV: "Concurso Público para a Prefeitura de Belo Horizonte - Diversos Cargos";
 *  - Quadrix: "Conselho Federal de Odontologia (CFO)";
 *  - Cebraspe: o nome é o órgão ("Câmara Municipal de Boa Vista/RR"), a sigla vem do nome abreviado e os cargos da
 *    lista `cargos` ([{"area": "ADVOGADO DA UNIÃO"}]).
 * O que não se encaixa fica sem órgão (null), sem chute.
 */
final class RegrasOrgaos
{
    private const UFS = ['AC', 'AL', 'AP', 'AM', 'BA', 'CE', 'DF', 'ES', 'GO', 'MA', 'MT', 'MS', 'MG', 'PA', 'PB', 'PR', 'PE', 'PI',
        'RJ', 'RN', 'RS', 'RO', 'RR', 'SC', 'SP', 'SE', 'TO'];
    private const BANCAS = ['FCC', 'CESGRANRIO', 'VUNESP', 'FUNRIO', 'IBFC', 'CEBRASPE', 'CESPE', 'FGV', 'QUADRIX', 'CONSULPLAN', 'IADES', 'AOCP',
        'IDECAN', 'IBGP', 'FUNDATEC', 'UFG', 'CS-UFG', 'CS UFG'];

    /**
     * O evento é um cargo de um concurso maior? É o caso do agregador (Estude Grátis), que publica uma prova por cargo:
     * código em minúsculas com hífens, fora dos portais ("portal-...") e das fontes que já publicam um evento por concurso
     * (sites da FGV e da Quadrix, catálogo oficial da Cebraspe, em maiúsculas).
     */
    public static function eventoPorCargo(string $banca, string $codigo): bool
    {
        if (str_starts_with($codigo, 'portal-') || in_array($banca, ['fgv', 'quadrix'], true)) return false;
        return (bool)preg_match('/^[a-z0-9]+(-[a-z0-9]+)+$/', $codigo);
    }

    /**
     * Chave do concurso a que o evento pertence: eventos por cargo do mesmo órgão (pelo número do órgão, já com os apelidos
     * resolvidos) e do mesmo ano formam um concurso ("o:<órgão>:<ano>"); os demais, e os sem órgão ou ano, são o próprio
     * concurso ("e:<id do evento>").
     */
    public static function chaveConcurso(string $banca, string $codigo, int|string $eventoId, ?int $orgaoId, ?int $ano): string
    {
        if ($orgaoId !== null && $ano !== null && $ano > 0 && self::eventoPorCargo($banca, $codigo)) return "o:$orgaoId:$ano";
        return 'e:' . $eventoId;
    }

    private const ESTADOS = ['acre' => 'ac', 'alagoas' => 'al', 'amapa' => 'ap', 'amazonas' => 'am', 'bahia' => 'ba', 'ceara' => 'ce',
        'distrito federal' => 'df', 'espirito santo' => 'es', 'goias' => 'go', 'maranhao' => 'ma', 'mato grosso do sul' => 'ms',
        'mato grosso' => 'mt', 'minas gerais' => 'mg', 'para' => 'pa', 'paraiba' => 'pb', 'parana' => 'pr', 'pernambuco' => 'pe', 'piaui' => 'pi',
        'rio de janeiro' => 'rj', 'rio grande do norte' => 'rn', 'rio grande do sul' => 'rs', 'rondonia' => 'ro', 'roraima' => 'rr',
        'santa catarina' => 'sc', 'sao paulo' => 'sp', 'sergipe' => 'se', 'tocantins' => 'to'];
    /** Órgãos cujo nome por extenso costuma aparecer também como sigla (TCE-PB, TRT 3ª Região, MPE-AL). */
    private const INSTITUICOES = '/^(tribunal|ministerio|defensoria|procuradoria|secretaria|agencia|conselho|instituto|universidade|policia|assembleia|banco|caixa|companhia|superintendencia|departamento|fundacao|empresa|advocacia|controladoria|camara dos deputados|senado)\b/';
    /** Siglas que, sozinhas, valem para vários órgãos (falta a UF ou a região). */
    private const AMBIGUAS = ['tre', 'trt', 'trf', 'tj', 'tje', 'tce', 'tcm', 'mp', 'mpe', 'mpt', 'dpe', 'pc', 'pm', 'pge', 'sefaz', 'detran', 'seduc',
        'ses', 'tc', 'cm', 'crea', 'crm', 'cro', 'crc', 'coren', 'oab', 'ifs', 'if', 'uf', 'prefeitura', 'camara', 'camaramunicipal', 'prefeituramunicipal'];
    private const VAZIAS = ['de', 'da', 'do', 'das', 'dos', 'e', 'a', 'o', 'para', 'em', 'regiao'];

    /** Chave de comparação (minúsculas, sem acento nem pontuação). */
    public static function chave(string $nome): string
    {
        return mb_substr(RegrasQuestoes::dobrarTexto($nome), 0, 200);
    }

    /** Forma compacta de um nome ou sigla: minúsculas, sem acento, sem espaços nem pontuação, "3ª Região" → "3". */
    public static function compacta(string $s): string
    {
        $c = self::chave($s);
        $c = (string)preg_replace('/(\d+)\s*[ªºa]?\s*regiao/u', '$1', $c);
        return (string)preg_replace('/[^a-z0-9]/', '', $c);
    }

    /**
     * Apelidos de um órgão, todos na forma compacta: o nome, a sigla (com a UF, quando houver) e, para tribunais, ministérios
     * e afins escritos por extenso, as siglas geradas pelas iniciais ("Tribunal de Contas do Estado da Paraíba" → tcepb e
     * tcpb; "Tribunal Regional do Trabalho da 3ª Região" → trt3). Dois nomes com um apelido em comum são o mesmo órgão.
     * @return array<string, string> apelido => origem (nome, sigla ou gerada)
     */
    public static function apelidos(string $nome, ?string $sigla = null, ?string $uf = null): array
    {
        $r = [];
        $ufc = $uf !== null ? mb_strtolower(trim($uf)) : '';
        $n = self::compacta($nome);
        if ($n !== '' && $ufc !== '' && !str_ends_with($n, $ufc)) $n .= $ufc;   // "MPE" + AL → mpeal
        if ($n === '' || in_array($n, self::AMBIGUAS, true)) return [];         // "TRT", "MPE" sem região nem UF: não dá para saber qual
        $r[$n] = 'nome';
        if ($sigla !== null && ($s = self::compacta($sigla)) !== '' && !in_array($s, self::AMBIGUAS, true)) {
            $r[$s] ??= 'sigla';
            if ($ufc !== '' && !str_ends_with($s, $ufc)) $r[$s . $ufc] ??= 'sigla';
        }
        $c = self::chave($nome);
        if (!preg_match(self::INSTITUICOES, $c)) return self::semNumeros($r);
        // UF no fim ("... do Estado da Paraíba", "... de São Paulo", "... - PB")
        $estado = $ufc;
        foreach (self::ESTADOS as $nomeUf => $sig) {
            if (preg_match('/\b' . preg_quote($nomeUf, '/') . '$/u', $c)) { $estado = $sig; $c = trim((string)preg_replace('/\b' . preg_quote($nomeUf, '/') . '$/u', '', $c)); break; }
        }
        if ($estado === '' && preg_match('/\b(' . implode('|', array_values(self::ESTADOS)) . ')$/u', $c, $m)) { $estado = $m[1]; $c = trim(substr($c, 0, -2)); }
        $com = '';
        $sem = '';
        foreach (preg_split('/\s+/', $c) ?: [] as $p) {
            if ($p === '' || in_array($p, self::VAZIAS, true)) continue;
            if (preg_match('/^(\d+)/', $p, $d)) { $com .= $d[1]; $sem .= $d[1]; continue; }
            $com .= $p[0];
            if ($p !== 'estado') $sem .= $p[0];
        }
        foreach ([$com, $sem] as $g) if (strlen($g) >= 2 && !in_array($g . $estado, self::AMBIGUAS, true)) $r[$g . $estado] ??= 'gerada';
        return self::semNumeros($r);
    }

    /**
     * Tira os apelidos só de algarismos ("2", "2019"): não identificam órgão nenhum, juntariam órgãos diferentes e, como
     * chave de array, o PHP os transforma em número.
     */
    private static function semNumeros(array $r): array
    {
        return array_filter($r, fn($k) => !ctype_digit((string)$k), ARRAY_FILTER_USE_KEY);
    }

    /**
     * @param ?string $cargosJson coluna acervo_eventos.cargos (Cebraspe)
     * @return array{orgao:?string, sigla:?string, uf:?string, cargos:list<string>}
     */
    public static function doConcurso(string $banca, ?string $nome, ?string $abreviado = null, ?string $cargosJson = null): array
    {
        $vazio = ['orgao' => null, 'sigla' => null, 'uf' => null, 'cargos' => []];
        $nome = trim((string)preg_replace('/\s+/u', ' ', str_replace(['–', '—'], '-', (string)$nome)));
        if ($banca === 'cebraspe') return self::cebraspe($nome, $abreviado, $cargosJson);
        if ($nome === '') return $vazio;
        if (preg_match('/^concurso p[uú]blico (?:para|da|do) (?:a |o |as |os )?(.+)$/iu', $nome, $m)) return self::comSigla($m[1]) + ['cargos' => []];
        if (preg_match('/^([^()]+?)\s*\(([^()]+)\)$/u', $nome, $m) && !str_contains($m[1], ' - ')) {
            [$org, $uf] = self::separarUf(trim($m[1]));
            return ['orgao' => $org, 'sigla' => trim($m[2]), 'uf' => $uf, 'cargos' => []];
        }
        $partes = array_values(array_filter(array_map('trim', explode(' - ', $nome)), fn($p) => $p !== ''));
        if (count($partes) >= 3 && in_array(mb_strtoupper($partes[0]), self::BANCAS, true) && preg_match('/^\d{4}$/', $partes[1])) {
            return self::orgaoPrimeiro(array_slice($partes, 2));
        }
        if (count($partes) >= 3 && preg_match('/^\d{4}$/', end($partes))) return self::cargoPrimeiro(array_slice($partes, 0, -1));
        return $vazio;
    }

    /**
     * Cargo do caderno entre os cargos do concurso: o único, se houver um só; senão o que tem mais palavras do cargo na
     * descrição ou no nome do arquivo (pelo menos metade e mais que os outros). Sem certeza: null.
     * @param array<int|string, string> $cargos id => nome
     */
    public static function cargoDoCaderno(array $cargos, string $descricao, string $nomeArquivo): int|string|null
    {
        if (!$cargos) return null;
        if (count($cargos) === 1) return array_key_first($cargos);
        $texto = ' ' . RegrasQuestoes::dobrarTexto($descricao . ' ' . str_replace(['_', '-'], ' ', $nomeArquivo)) . ' ';
        $notas = [];
        foreach ($cargos as $id => $nome) {
            $palavras = array_values(array_filter(explode(' ', self::chave($nome)), fn($p) => mb_strlen($p) > 2 && !in_array($p, ['das', 'dos', 'para', 'area'], true)));
            if (!$palavras) continue;
            $achadas = count(array_filter($palavras, fn($p) => str_contains($texto, " $p ")));
            $notas[$id] = [$achadas / count($palavras), $achadas];
        }
        uasort($notas, fn($a, $b) => [$b[0], $b[1]] <=> [$a[0], $a[1]]);
        $ids = array_keys($notas);
        if (!$ids || $notas[$ids[0]][0] < 0.5) return null;
        if (isset($ids[1]) && $notas[$ids[1]] == $notas[$ids[0]]) return null;
        return $ids[0];
    }

    private static function cebraspe(string $nome, ?string $abreviado, ?string $cargosJson): array
    {
        $cargos = [];
        foreach ((is_string($cargosJson) ? json_decode($cargosJson, true) : null) ?: [] as $c) {
            $n = trim((string)($c['area'] ?? $c['nome'] ?? ''));
            if ($n !== '' && !in_array($n, $cargos, true)) $cargos[] = self::titulo($n);
        }
        $sigla = null;
        if ($abreviado && preg_match('/^([A-ZÀ-Ú][A-ZÀ-Ú0-9\/]{1,14})(?=[\s_-]|$)/u', trim($abreviado), $m)) $sigla = $m[1];
        $base = trim((string)preg_replace('/_.*$/u', '', $nome));
        if ($base === '') return ['orgao' => $sigla, 'sigla' => $sigla, 'uf' => null, 'cargos' => $cargos];
        [$org, $uf] = self::separarUf($base);
        return ['orgao' => $org, 'sigla' => $sigla, 'uf' => $uf, 'cargos' => $cargos];
    }

    /** "TRF - 3ª REGIÃO - Analista Judiciário - Contadoria" → órgão "TRF 3ª REGIÃO", cargo "Analista Judiciário - Contadoria". */
    private static function orgaoPrimeiro(array $p): array
    {
        $org = [array_shift($p)];
        $uf = null;
        while ($p) {
            $prox = $p[0];
            if (self::ehUf($prox)) { $uf = mb_strtoupper($prox); array_shift($p); continue; }
            if (preg_match('/^\d+ª\s*regi[aã]o/iu', $prox)) {
                if (preg_match('/\((\w{2})\)/u', $prox, $m) && self::ehUf($m[1])) $uf = mb_strtoupper($m[1]);
                $org[] = trim((string)preg_replace('/\s*\(\w{2}\)\s*/u', '', $prox));
                array_shift($p);
                continue;
            }
            break;
        }
        [$o, $uf2] = self::separarUf(implode(' ', $org));
        return ['orgao' => $o, 'sigla' => null, 'uf' => $uf ?? $uf2, 'cargos' => $p ? [implode(' - ', $p)] : []];
    }

    /** "Arquivista - Câmara de Belo Horizonte - MG" → cargo "Arquivista", órgão "Câmara de Belo Horizonte", UF MG. */
    private static function cargoPrimeiro(array $p): array
    {
        $uf = null;
        if ($p && self::ehUf(end($p))) $uf = mb_strtoupper((string)array_pop($p));
        if (count($p) < 2) return ['orgao' => null, 'sigla' => null, 'uf' => null, 'cargos' => []];
        $org = (string)array_pop($p);
        [$o, $uf2] = self::separarUf($org);
        return ['orgao' => $o, 'sigla' => null, 'uf' => $uf ?? $uf2, 'cargos' => [implode(' - ', $p)]];
    }

    /** "Secretaria ... do Sergipe - SEASIC" → órgão e sigla; "Prefeitura de BH - Diversos Cargos" → só o órgão. */
    private static function comSigla(string $resto): array
    {
        $partes = array_values(array_filter(array_map('trim', explode(' - ', $resto)), fn($p) => $p !== ''));
        $org = array_shift($partes) ?? '';
        $sigla = null;
        foreach ($partes as $p) if (preg_match('/^[A-ZÀ-Ú][A-ZÀ-Ú0-9\/-]{1,14}$/u', $p) && !self::ehUf($p)) { $sigla = $p; break; }
        [$o, $uf] = self::separarUf($org);
        return ['orgao' => $o, 'sigla' => $sigla, 'uf' => $uf];
    }

    /** Tira "/RR" ou " - RR" do fim do nome do órgão. @return array{0:?string, 1:?string} */
    private static function separarUf(string $org): array
    {
        $org = trim($org);
        if (preg_match('#^(.+?)\s*/\s*(\w{2})$#u', $org, $m) && self::ehUf($m[2])) return [trim($m[1]), mb_strtoupper($m[2])];
        return [$org !== '' ? $org : null, null];
    }

    private static function ehUf(string $s): bool
    {
        return in_array(mb_strtoupper(trim($s)), self::UFS, true) && mb_strlen(trim($s)) === 2;
    }

    /** "ADVOGADO DA UNIÃO" → "Advogado da União" (só quando vem tudo em maiúsculas). */
    private static function titulo(string $s): string
    {
        if ($s !== mb_strtoupper($s)) return $s;
        $menores = ['da', 'de', 'do', 'das', 'dos', 'e', 'em', 'a', 'o'];
        $palavras = explode(' ', mb_strtolower($s));
        foreach ($palavras as $i => $w) if ($i === 0 || !in_array($w, $menores, true)) $palavras[$i] = mb_convert_case($w, MB_CASE_TITLE);
        return implode(' ', $palavras);
    }
}
