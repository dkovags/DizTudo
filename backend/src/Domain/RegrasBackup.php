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
        $banca = self::pastaBanca($a);
        $nome = trim((string)($a['nome'] ?? '')) ?: $a['evento'];
        $ano = (int)($a['ano'] ?? 0);
        $pasta = ($ano > 0 ? "$ano - " : 'Sem ano - ') . self::limpar($nome, 110);
        if (in_array($a['repetido'] ?? false, [true, 't', 'true', 1, '1'], true)) $pasta .= ' (' . self::limpar($a['evento'], 60) . ')';
        $arquivo = trim((string)($a['nome_arquivo'] ?? '')) ?: basename($a['objeto']);
        $sub = self::SUBPASTAS[RegrasAcervo::categoria($a['tipo'])] ?? null;   // provas e gabaritos separados dentro do concurso
        return rtrim($raiz, '/') . "/$grupo/$banca/$pasta/" . ($sub ? "$sub/" : '') . self::nomeArquivo($arquivo);
    }

    /** Pasta de banca para os concursos que a banca do acervo só publicou: os de outra organizadora vão para a pasta dela,
     * se for uma das bancas do DizTudo, ou para "Outras bancas" (pedido do Diego, 09/12/2026). */
    public const OUTRAS = 'Outras bancas';

    public static function pastaBanca(array $a): string
    {
        $org = trim((string)($a['organizadora'] ?? ''));
        if ($org !== '' && $org !== $a['banca']) return self::NOMES[$org] ?? self::OUTRAS;
        return self::NOMES[$a['banca']] ?? ucfirst($a['banca']);
    }

    /**
     * Compara as cópias registradas com o inventário do destino.
     * @param list<array<string, mixed>> $copias linhas de acervo_backups (arquivo_id, caminho, bytes, md5, ...)
     * @param array<string, array{id:string, tamanho:int, md5:?string, travado:bool}> $inventario caminho => arquivo no destino
     * @return array{recopiar: array<string,string>, ok: array<string, array{bloqueado:bool}>, sem_md5: array<string, array{0:array, 1:?string}>, travar: array<string,string>}
     *   recopiar: arquivo_id => motivo; ok: íntegras; sem_md5: cópias antigas a conferir pelo original (linha, MD5 do destino);
     *   travar: id no destino => arquivo_id das íntegras ainda sem trava
     */
    public static function conferir(array $copias, array $inventario): array
    {
        $r = ['recopiar' => [], 'ok' => [], 'sem_md5' => [], 'travar' => []];
        foreach ($copias as $c) {
            $id = (string)$c['arquivo_id'];
            $f = $inventario[(string)$c['caminho']] ?? null;
            if ($f === null) { $r['recopiar'][$id] = 'ausente no Drive'; continue; }
            if (($c['bytes'] ?? null) !== null && (int)$c['bytes'] !== (int)$f['tamanho']) { $r['recopiar'][$id] = 'tamanho diferente no Drive'; continue; }
            $md5 = $c['md5'] ?? null;
            if ($md5 !== null && $f['md5'] !== null && $md5 !== $f['md5']) { $r['recopiar'][$id] = 'conteúdo diferente no Drive'; continue; }
            if ($md5 === null) { $r['sem_md5'][$id] = [$c, $f['md5']]; continue; }
            $r['ok'][$id] = ['bloqueado' => (bool)$f['travado']];
            if (!$f['travado']) $r['travar'][(string)$f['id']] = $id;
        }
        return $r;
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
