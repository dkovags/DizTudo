<?php
declare(strict_types=1);
require __DIR__ . '/../src/Domain/RegrasIntegridade.php';
use DizTudo\Domain\RegrasIntegridade as R;
$q = fn(int $n) => ['n'=>$n,'tipo'=>'multipla_5','alternativas'=>['a','b','c','d','e']];
$g = array_fill_keys(range(1,50),'A');
$ok = array_map($q,range(1,50));
$testes = [
 'integro' => [R::conferir($ok,$g),false,[]],
 'extremidades perdidas' => [R::conferir(array_map($q,range(2,49)),$g),true,['questoes_ausentes_no_caderno:2']],
 'buraco interno' => [R::conferir([$q(1),$q(3)],null),true,['numeracao_com_buracos:1']],
 'duplicacao' => [R::conferir([$q(1),$q(1)],null),true,['numeracao_duplicada:1']],
 'sem gabarito' => [R::conferir($ok,[]),false,['sem_gabarito']],
 'gabarito parcial' => [R::conferir($ok,array_slice($g,0,49,true)),true,['questoes_sem_resposta_no_gabarito:1']],
 'inicio 51 valido' => [R::conferir(array_map($q,range(51,60)),array_fill_keys(range(51,60),'B')),false,[]],
 'alternativa vazia' => [R::conferir([['n'=>1,'tipo'=>'multipla_4','alternativas'=>['a','b','','d']]],null),true,['alternativas_incompletas:1']],
 'tres alternativas' => [R::conferir([['n'=>1,'tipo'=>'multipla','alternativas'=>['a','b','c']]],null),true,['alternativas_incompletas:1']],
 'certo errado' => [R::conferir([['n'=>1,'tipo'=>'certo_errado','alternativas'=>[]]],[1=>'C']),false,[]],
];
foreach ($testes as $nome => [$r,$bloqueia,$problemas]) {
    if ($r !== ['problemas'=>$problemas,'bloqueia'=>$bloqueia]) throw new RuntimeException($nome . ': ' . json_encode($r));
}
echo count($testes) . " testes de integridade aprovados.\n";
