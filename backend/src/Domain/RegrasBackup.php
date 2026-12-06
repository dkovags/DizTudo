<?php
declare(strict_types=1);

namespace DizTudo\Domain;

/**
 * Onde cada PDF do acervo fica na cópia de segurança (Dropbox, Google Drive):
 *   <raiz>/Editais/<Banca>/<ano> - <concurso>/<arquivo>              editais de qualquer tipo
 *   <raiz>/Provas e Gabaritos/<Banca>/<ano> - <concurso>/Provas/<arquivo>      provas objetivas e discursivas
 *   <raiz>/Provas e Gabaritos/<Banca>/<ano> - <concurso>/Gabaritos/<arquivo>   gabaritos e padrões de resposta
 *   (categoria "outro": subpasta Outros)
 * Quando dois concursos da mesma banca têm o mesmo ano e nome, o código do concurso vai entre parênteses.
 */
final class RegrasBackup
{
    /** Dentro de cada concurso de "Provas e Gabaritos": uma subpasta por categoria (os editais não têm subpasta). */
    public const SUBPASTAS = ['prova' => 'Provas', 'gabarito' => 'Gabaritos', 'outro' => 'Outros'];

    public const NOMES = ['cebraspe' => 'Cebraspe', 'fgv' => 'FGV', 'fcc' => 'FCC', 'vunesp' => 'Vunesp', 'funrio' => 'Funrio',
        'quadrix' => 'Quadrix', 'consulplan' => 'Consulplan', 'cesgranrio' => 'Cesgranrio', 'ibfc' => 'IBFC',
        'iades' => 'IADES', 'aocp' => 'AOCP', 'idecan' => 'Idecan', 'ibgp' => 'IBGP', 'fundatec' => 'Fundatec', 'ufg' => 'UFG'];

    /**
     * @param array{banca:string,tipo:?string,evento:string,ano:?string,nome:?string,nome_arquivo:?string,objeto:string,repetido?:mixed} $a
     */
    public static function caminho(string $raiz, array $a): string
    {
        $grupo = RegrasAcervo::categoria($a['tipo']) === 'edital' ? 'Editais' : 'Provas e Gabaritos';
        $banca = self::NOMES[$a['banca']] ?? ucfirst($a['banca']);
        $nome = trim((string)($a['nome'] ?? '')) ?: $a['evento'];
        $ano = (int)($a['ano'] ?? 0);
        $pasta = ($ano > 0 ? "$ano - " : 'Sem ano - ') . self::limpar($nome, 110);
        if (in_array($a['repetido'] ?? false, [true, 't', 'true', 1, '1'], true)) $pasta .= ' (' . self::limpar($a['evento'], 60) . ')';
        $arquivo = trim((string)($a['nome_arquivo'] ?? '')) ?: basename($a['objeto']);
        $sub = self::SUBPASTAS[RegrasAcervo::categoria($a['tipo'])] ?? null;   // provas e gabaritos separados dentro do concurso
        return rtrim($raiz, '/') . "/$grupo/$banca/$pasta/" . ($sub ? "$sub/" : '') . self::nomeArquivo($arquivo);
    }

    /** Acrescenta o id antes da extensão, para desfazer uma colisão de caminhos. */
    public static function comId(string $caminho, string $id): string
    {
        $i = strrpos($caminho, '.');
        $barra = strrpos($caminho, '/');
        return ($i !== false && $i > $barra) ? substr($caminho, 0, $i) . " [$id]" . substr($caminho, $i) : "$caminho [$id]";
    }

    private static function nomeArquivo(string $nome): string
    {
        $ext = strtolower(pathinfo($nome, PATHINFO_EXTENSION));
        $base = $ext !== '' ? substr($nome, 0, -strlen($ext) - 1) : $nome;
        if (!in_array($ext, ['pdf', 'zip'], true)) { $base = $nome; $ext = 'pdf'; }
        return self::limpar($base, 150) . ".$ext";
    }

    /** Tira caracteres que o Dropbox, o Google Drive ou o Windows recusam e limita o tamanho do nome. */
    public static function limpar(string $s, int $max): string
    {
        if (class_exists(\Normalizer::class)) $s = \Normalizer::normalize($s, \Normalizer::FORM_C) ?: $s;
        $s = preg_replace('/[\x00-\x1F\x7F\/\\\\<>:"|?*]+/u', ' ', $s) ?? $s;
        $s = preg_replace('/\s+/u', ' ', $s) ?? $s;
        $s = trim(mb_substr(trim($s), 0, $max), " .");
        return $s === '' ? 'sem nome' : $s;
    }
}
