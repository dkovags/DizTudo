<?php
// uso: php validar_dir.php <pasta> – confere cada estrutura com as regras do DizTudo (cargos lidos, códigos válidos, limites)
require '/home/claude/diztudo/backend/src/bootstrap.php';
use DizTudo\Domain\RegrasEdital;
$D = json_decode((string)file_get_contents('/home/claude/classif/disciplinas.json'), true);
$disc = []; foreach ($D as $c => $v) $disc[$c] = ['nome' => $v['nome'], 'apelidos' => $v['apelidos'] ?? []];
$A = []; foreach (json_decode((string)file_get_contents('/home/claude/classif/assuntos.json'), true) as $x) $A["$x[0]|$x[1]"] = true;
$t = ['editais' => 0, 'cargos' => 0, 'cargos_perdidos' => 0, 'codigo_invalido' => 0, 'disc_acima_200' => 0, 'disc_acima_500' => 0, 'cargo_acima_60_disc' => 0, 'topico_300' => 0, 'cargo_nome_200' => 0, 'cargos_acima_150' => 0];
$grandes = [];
foreach (glob($argv[1] . '/*.json') as $arq) {
    $j = json_decode((string)file_get_contents($arq), true); $id = basename($arq, '.json');
    $lido = RegrasEdital::lerTodos($j, $disc);
    $t['editais']++; $t['cargos'] += count($lido['cargos']); $perd = count($j['cargos']) - count($lido['cargos']); $t['cargos_perdidos'] += $perd;
    if (count($j['cargos']) > 150) $t['cargos_acima_150']++;
    $g = false;
    foreach ($j['cargos'] as $c) { if (count($j['comuns']) + count($c['disciplinas']) > 60) $t['cargo_acima_60_disc']++; if (mb_strlen($c['cargo']) > 200) $t['cargo_nome_200']++; }
    foreach (array_merge($j['comuns'], ...array_map(fn($c) => $c['disciplinas'], $j['cargos'])) as $d) {
        $n = count($d['topicos']); if ($n > 200) { $t['disc_acima_200']++; $g = true; } if ($n > 500) $t['disc_acima_500']++;
        if (($d['disciplina'] ?? '') !== '' && !isset($disc[$d['disciplina']])) $t['codigo_invalido']++;
        foreach ($d['topicos'] as $x) {
            if (mb_strlen(is_array($x) ? $x['texto'] : $x) > 300) $t['topico_300']++;
            foreach (is_array($x) ? $x['assuntos'] : [] as $l) if (!isset($disc[$l['disciplina']]) || ($l['assunto'] !== null && !isset($A[$l['disciplina'] . '|' . $l['assunto']]))) $t['codigo_invalido']++;
        }
    }
    if ($g || $perd) $grandes[] = "$id" . ($perd ? "(perde $perd cargos)" : '');
}
print_r($t); echo 'editais com disciplina acima de 200 tópicos ou cargo perdido: ' . implode(' ', $grandes) . "\n";
