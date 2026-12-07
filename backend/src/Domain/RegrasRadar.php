<?php
declare(strict_types=1);
namespace DizTudo\Domain;

final class RegrasRadar
{
    public static function relevante(string $texto): bool
    {
        return (bool)preg_match('/concurso[s]?\s+p[uú]blico[s]?|certame\s+p[uú]blico|provimento\s+de\s+cargos/iu', $texto)
            && !preg_match('/concurso\s+(?:de\s+)?(?:projetos|fotografia|cultural|liter[aá]rio|arquitetura)/iu', $texto);
    }

    /** Reconhece menções explícitas; não inventa quantidade, especialidade ou escolaridade.
     *  Resultado sempre a validar: um trecho contratual pode citar cargo de outro certame. */
    public static function cargos(string $texto): array
    {
        preg_match_all('/\b(?:cargo(?:s)?\s+de\s+|cargo\s*:\s*)([^;\n.]{3,140})/iu', $texto, $m);
        $r = [];
        foreach ($m[1] as $i => $nome) {
            $nome = trim(preg_split('/\s+(?:com\s+|para\s+|e\s+cadastro|totalizando|previst[oa]s?)/iu', $nome, 2)[0]);
            if (mb_strlen($nome) < 3 || preg_match('/^(?:n[ií]vel|provimento|carreira|que|acordo|vagas)\b/iu', $nome)) continue;
            $r[mb_strtolower($nome)] = ['cargo'=>$nome,'evidencia'=>$m[0][$i],'confiabilidade'=>'a_validar'];
        }
        return array_values($r);
    }

    public static function pdf(string $bytes): bool
    {
        return str_starts_with($bytes, '%PDF-') && str_contains(substr($bytes, -4096), '%%EOF');
    }
}
