<?php
declare(strict_types=1);
require __DIR__ . '/../src/Domain/RegrasIntegridade.php';
use DizTudo\Domain\RegrasIntegridade as R;
$q = fn(int $n) => ['n'=>$n,'tipo'=>'multipla_5','alternativas'=>['a','b','c','d','e']];
$q4 = fn(int $n) => ['n'=>$n,'tipo'=>'multipla_4','alternativas'=>['a','b','c','d']];
$inc = fn(int $n) => ['n'=>$n,'tipo'=>'multipla','alternativas'=>['a','b','c']];
$g = array_fill_keys(range(1,50),'A');
$ok = array_map($q,range(1,50));
$sem = fn(array $l, array $tirar) => array_values(array_filter($l, fn($x) => !in_array($x['n'], $tirar, true)));
$troca = fn(array $l, int $n, array $nova) => array_map(fn($x) => $x['n'] === $n ? $nova : $x, $l);
$testes = [
 'integro' => [R::conferir($ok,$g), false, [], []],
 'extremidades perdidas (poucas ausentes)' => [R::conferir(array_map($q,range(2,49)),$g), false, ['questoes_ausentes_no_caderno:2'], []],
 'gabarito de outro caderno (muitas ausentes)' => [R::conferir(array_map($q,range(1,30)),$g), true, ['questoes_ausentes_no_caderno:20'], []],
 'um buraco: segura a anterior' => [R::conferir($sem($ok,[20]),null), false, ['numeracao_com_buracos:1','questoes_seguradas:1'], [19]],
 'três buracos: revisão' => [R::conferir($sem($ok,[10,20,30]),null), true, ['numeracao_com_buracos:3','questoes_seguradas:3'], [9,19,29]],
 'duplicação' => [R::conferir(array_merge($ok,[$q(1)]),null), true, ['numeracao_duplicada:1'], []],
 'sem gabarito' => [R::conferir($ok,[]), false, ['sem_gabarito'], []],
 'gabarito parcial' => [R::conferir($ok,array_slice($g,0,49,true)), false, ['questoes_sem_resposta_no_gabarito:1'], []],
 'início 51 válido' => [R::conferir(array_map($q,range(51,60)),array_fill_keys(range(51,60),'B')), false, [], []],
 'alternativa vazia segurada' => [R::conferir($troca($ok,7,['n'=>7,'tipo'=>'multipla_4','alternativas'=>['a','b','','d']]),null), false, ['alternativas_incompletas:1','questoes_seguradas:1'], [7]],
 'três alternativas segurada' => [R::conferir($troca($ok,8,$inc(8)),null), false, ['alternativas_incompletas:1','questoes_seguradas:1'], [8]],
 'tipo minoritário segurado' => [R::conferir($troca($ok,3,$q4(3)),null), false, ['questoes_seguradas:1'], [3]],
 'fórmulas perdidas, numeração completa: até 25%' => [R::conferir(array_map(fn($n) => $n <= 12 ? $inc($n) : $q($n), range(1,50)),null), false, ['alternativas_incompletas:12','questoes_seguradas:12'], range(1,12)],
 'defeitos demais: revisão' => [R::conferir(array_map(fn($n) => $n <= 13 ? $inc($n) : $q($n), range(1,50)),null), true, ['alternativas_incompletas:13','questoes_seguradas:13'], range(1,13)],
 'com buraco, mais de 10%: revisão' => [R::conferir($sem(array_map(fn($n) => $n <= 5 ? $inc($n) : $q($n), range(1,50)), [30]),null), true, ['numeracao_com_buracos:1','alternativas_incompletas:5','questoes_seguradas:6'], [1,2,3,4,5,29]],
 'alternativa só com a letra' => [R::conferir($troca($ok,9,['n'=>9,'tipo'=>'multipla_5','alternativas'=>['a','(B)','c','d','e']]),null), false, ['questoes_seguradas:1'], [9]],
 'poucas boas: revisão' => [R::conferir(array_map($q,range(1,9)),null), true, [], []],
 'certo errado' => [R::conferir(array_map(fn($n) => ['n'=>$n,'tipo'=>'certo_errado','alternativas'=>[]], range(1,20)),array_fill_keys(range(1,20),'C')), false, [], []],
];
foreach ($testes as $nome => [$r,$bloqueia,$problemas,$seguradas]) {
    if ($r !== ['problemas'=>$problemas,'bloqueia'=>$bloqueia,'seguradas'=>$seguradas]) throw new RuntimeException($nome . ': ' . json_encode($r));
}
$mot = R::motivosDefeito([
    ['n' => 1, 'tipo' => 'multipla_5', 'alternativas' => ['a', 'b', 'c', 'd', 'e']],
    ['n' => 2, 'tipo' => 'multipla_5', 'alternativas' => ['a', 'b', 'c', 'd']],
    ['n' => 3, 'tipo' => 'multipla_5', 'alternativas' => ['a', '(B)', 'c', 'd', 'e']],
    ['n' => 4, 'tipo' => 'multipla_5', 'alternativas' => ['a', 'b', 'c', 'd', 'e']],
    ['n' => 6, 'tipo' => 'certo_errado', 'alternativas' => ['x']],
]);
if ($mot !== [2 => 'alternativas_faltando', 3 => 'alternativa_perdida', 4 => 'antes_de_buraco', 6 => 'alternativas_em_certo_errado']) throw new RuntimeException('motivos: ' . json_encode($mot));
echo count($testes) . " testes de integridade aprovados.\n";
