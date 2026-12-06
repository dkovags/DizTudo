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
    public const MAX_TOPICOS = 200;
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
            foreach (array_slice(is_array($d['topicos'] ?? null) ? $d['topicos'] : [], 0, self::MAX_TOPICOS) as $t) {
                $t = trim(mb_substr((string)$t, 0, self::MAX_TEXTO));
                if ($t !== '') $topicos[] = $t;
            }
            $q = (int)($d['questoes'] ?? 0);
            $chave = ($bloco ?? '') . '|' . ($nomeBloco ?? '');
            $blocos[$chave] ??= ['bloco' => $bloco, 'nome_original' => $nomeBloco, 'questoes' => null, 'conteudos' => []];
            $blocos[$chave]['conteudos'][] = ['disciplina' => self::reconhecer($nome, $disciplinas), 'nome_original' => $nome,
                'questoes' => $q > 0 && $q <= 300 ? $q : null, 'topicos' => $topicos];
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
}
