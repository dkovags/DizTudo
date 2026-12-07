<?php
declare(strict_types=1);
require __DIR__ . '/../src/Domain/RegrasPacotes.php';
use DizTudo\Domain\RegrasPacotes;

$total = 0;
function confere(bool $ok, string $nome): void
{
    global $total;
    $total++;
    if (!$ok) throw new RuntimeException('FALHOU: ' . $nome);
}
$texto = "=== Cargo A.pdf ===\n1 Primeira questão\n2 Segunda\n\n=== Cargo B.PDF ===\n1 Outro cargo\n2 Outra questão";
$r = RegrasPacotes::desmembrar($texto);
confere(count($r) === 2, 'dois PDFs');
confere(array_column($r, 'ordem') === [1, 2], 'ordens independentes');
confere($r[0]['texto'] === "1 Primeira questão\n2 Segunda", 'primeiro texto sem mistura');
confere($r[1]['texto'] === "1 Outro cargo\n2 Outra questão", 'segundo texto sem mistura');
confere($r[1]['nome'] === 'Cargo B.PDF', 'extensão maiúscula');
confere($r[0]['sha256_texto'] === hash('sha256', $r[0]['texto']), 'hash do texto');
confere(RegrasPacotes::desmembrar(str_replace("\n", "\r\n", $texto)) === $r, 'CRLF');
confere(RegrasPacotes::desmembrar($texto) === $r, 'reexecução determinística');
$repetidos = RegrasPacotes::desmembrar("=== igual.pdf ===\nA\n=== igual.pdf ===\nB");
confere(count($repetidos) === 2 && $repetidos[0]['ordem'] !== $repetidos[1]['ordem'], 'nomes repetidos preservados');
$vazios = RegrasPacotes::desmembrar("=== a.pdf ===\n\n=== b.pdf ===\nB\n=== c.pdf ===");
confere(array_column($vazios, 'texto') === ['', 'B', ''], 'textos vazios preservados');
confere(RegrasPacotes::ehPacote('provas.ZIP', null), 'ZIP mesmo sem texto');
confere(RegrasPacotes::ehPacote('provas.pdf', $texto), 'marcador mesmo com extensão PDF');
confere(!RegrasPacotes::ehPacote('provas.pdf', 'Questão comum'), 'PDF comum não bloqueado');
confere(count(RegrasPacotes::desmembrar("=== unica.pdf ===\n1 Teste")) === 1, 'ZIP de um PDF');
foreach (['sem marcador', "texto perdido\n=== a.pdf ===\nA", ''] as $invalido) {
    $recusou = false;
    try { RegrasPacotes::desmembrar($invalido); } catch (InvalidArgumentException) { $recusou = true; }
    confere($recusou, 'entrada inválida recusada');
}
echo "$total testes de pacotes passaram.\n";
