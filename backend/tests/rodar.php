<?php
declare(strict_types=1);

// Testes da API sem dependências: php tests/rodar.php
// Cobrem as regras do domínio (estado e IA), o roteador e o JSON. O teste com banco está em tests/integracao.php.
require __DIR__ . '/../src/bootstrap.php';

use DizTudo\Domain\ErroValidacao;
use DizTudo\Domain\RegrasAcervo;
use DizTudo\Domain\RegrasEstado;
use DizTudo\Domain\RegrasIa;
use DizTudo\Http\HttpException;
use DizTudo\Http\Request;
use DizTudo\Http\Router;
use DizTudo\Infra\Ia\ErroIa;
use DizTudo\Infra\Db\Json;
use DizTudo\Infra\Gemini\ClienteGemini;

$falhas = 0;
$total = 0;
function confere(bool $ok, string $nome, string $detalhe = ''): void
{
    global $falhas, $total;
    $total++;
    if (!$ok) {
        $falhas++;
        echo "FALHOU: $nome" . ($detalhe ? "\n  $detalhe" : '') . "\n";
    }
}
function igual(mixed $a, mixed $b, string $nome): void
{
    confere($a === $b, $nome, 'esperado ' . json_encode($b, JSON_UNESCAPED_UNICODE) . "\n  obtido   " . json_encode($a, JSON_UNESCAPED_UNICODE));
}
function lanca(callable $fn, string $classe, string $nome): void
{
    try {
        $fn();
        confere(false, $nome, "esperava $classe");
    } catch (\Throwable $e) {
        confere($e instanceof $classe, $nome, get_class($e) . ': ' . $e->getMessage());
    }
}
$dados = fn(string $j) => Json::decodificar($j);
$valido = fn(string $j) => RegrasEstado::validarDados($dados($j), strlen($j));

// ------------------------------------------------------------------ estado padrão e estado real
$padrao = '{"cargo":"","banca":"cebraspe","prova":"","prog":"","disc":[],"horas":[4,2,2,2,2,2,4],"horasDia":{},"prof":{},"done":{},"estudos":{},"materiais":[],"aulaFeita":{},"agenda":{},"remanejados":{},"fila":[],"foco":"fraco","link":"","cargoAlvo":""}';
confere(is_object($valido($padrao)), 'estado padrão da interface é aceito');
$real = '{"cargo":"Analista Legislativo","banca":"cebraspe","prova":"2027-01-17","prog":"x","horas":[4,2,2,2,2,2.5,4],"horasDia":{"2026-12-24":0},'
    . '"disc":[{"nome":"Língua Portuguesa","q":12,"auto":2,"material":true,"top":[{"nome":"Crase","inc":1.5},{"nome":"Regência","inc":1}]}],'
    . '"prof":{"lingua-portuguesa|crase":{"p":0.4,"n":5,"ok":2,"erros":{"conceito":3}}},"done":{"2026-12-05|x|0":true},"fila":[{"id":"a"}]}';
confere(is_object($valido($real)), 'estado com edital, desempenho e horários especiais é aceito');
igual(Json::codificar($valido('{"prof":{},"fila":[]}')), '{"prof":{},"fila":[]}', 'objeto vazio continua {} e lista vazia continua []');

// ------------------------------------------------------------------ o que é recusado
foreach ([
    ['[]', 'dados em lista'],
    ['{"horas":[4,2,2]}', 'horas sem os 7 dias'],
    ['{"horas":[4,2,2,2,2,2,25]}', 'mais de 24 horas num dia'],
    ['{"horas":[4,2,2,2,2,2,"4"]}', 'horas em texto'],
    ['{"horasDia":{"2026-02-30":2}}', 'data especial inexistente'],
    ['{"prova":"17/01/2027"}', 'data da prova fora do formato'],
    ['{"banca":"inventada"}', 'banca desconhecida'],
    ['{"foco":"tudo"}', 'foco desconhecido'],
    ['{"disc":[{"nome":"","q":1,"auto":2,"top":[]}]}', 'disciplina sem nome'],
    ['{"disc":[{"nome":"A","q":1,"auto":6,"top":[]}]}', 'autoavaliação acima de 5'],
    ['{"disc":[{"nome":"A","q":1,"auto":2}]}', 'disciplina sem tópicos'],
    ['{"prof":{"a|b":{"p":1.4,"n":1,"ok":1}}}', 'domínio acima de 100%'],
    ['{"prof":{"a|b":{"p":0.5,"n":1,"ok":3}}}', 'mais acertos que respostas'],
    ['{"done":[]}', 'concluídos em lista'],
] as [$j, $nome]) {
    lanca(fn() => $valido($j), ErroValidacao::class, "recusa: $nome");
}
lanca(fn() => RegrasEstado::validarDados($dados('{}'), RegrasEstado::MAX_DADOS_BYTES + 1), ErroValidacao::class, 'recusa dados grandes demais');
$muitas = '{"disc":[' . implode(',', array_fill(0, RegrasEstado::MAX_DISCIPLINAS + 1, '{"nome":"A","q":1,"auto":2,"top":[]}')) . ']}';
lanca(fn() => $valido($muitas), ErroValidacao::class, 'recusa disciplinas demais');

// ------------------------------------------------------------------ provas
$provas = '[{"id":"ab12","tipo":"prova","nome":"Caderno","itens":[{"n":1,"texto":"x"}],"bases":{},"gab":null},{"id":"cd34","tipo":"gab","nome":"Gabarito","resp":{"1":"C","2":"E"}}]';
confere(is_array(RegrasEstado::validarProvas($dados($provas), strlen($provas))), 'caderno e gabarito são aceitos');
lanca(fn() => RegrasEstado::validarProvas($dados('{}'), 2), ErroValidacao::class, 'provas fora de lista');
lanca(fn() => RegrasEstado::validarProvas($dados('[{"id":"a","tipo":"outro"}]'), 30), ErroValidacao::class, 'tipo de prova desconhecido');
lanca(fn() => RegrasEstado::validarProvas($dados('[{"id":"a","tipo":"gab","resp":[]}]'), 30), ErroValidacao::class, 'gabarito sem respostas');
lanca(fn() => RegrasEstado::validarProvas($dados('[]'), RegrasEstado::MAX_PROVAS_BYTES + 1), ErroValidacao::class, 'provas grandes demais');

// ------------------------------------------------------------------ IA
igual(RegrasIa::extrairJson('{"a":1}')->a, 1, 'JSON puro');
igual(RegrasIa::extrairJson("Claro!\n```json\n[{\"x\":2}]\n```")[0]->x, 2, 'JSON em bloco de código');
igual(RegrasIa::extrairJson('Segue: {"itens":[1,2]} pronto.')->itens, [1, 2], 'JSON no meio do texto');
igual(RegrasIa::extrairJson('sem json aqui'), null, 'texto sem JSON');
lanca(fn() => RegrasIa::validarPrompt(''), ErroValidacao::class, 'pedido vazio');
lanca(fn() => RegrasIa::validarPrompt(str_repeat('a', RegrasIa::MAX_PROMPT + 1)), ErroValidacao::class, 'pedido longo demais');
confere(RegrasIa::dentroDoLimite(299, 300) && !RegrasIa::dentroDoLimite(300, 300), 'limite diário');

// ------------------------------------------------------------------ resposta do Gemini
$g = ClienteGemini::lerResposta(['candidates' => [['content' => ['parts' => [['text' => 'pensando', 'thought' => true], ['text' => '{"a":'], ['text' => '1}']]]]],
    'usageMetadata' => ['promptTokenCount' => 12, 'candidatesTokenCount' => 7]]);
igual($g, ['texto' => '{"a":1}', 'entrada' => 12, 'saida' => 7], 'Gemini: junta as partes e ignora o raciocínio');
lanca(fn() => ClienteGemini::lerResposta(['candidates' => [['finishReason' => 'SAFETY']]]), ErroIa::class, 'Gemini: resposta bloqueada vira erro');

// ------------------------------------------------------------------ acervo
foreach ([
    ['PROVA OBJETIVA  – CONHECIMENTOS BÁSICOS – CARGOS 1 E 2', 'prova_objetiva'],
    ['GABARITO DEFINITIVO – CONHECIMENTOS ESPECÍFICOS – CARGO 1', 'gabarito_definitivo'],
    ['Gabarito preliminar - cargo 3', 'gabarito_preliminar'],
    ['PADRÃO DEFINITIVO DE RESPOSTA - PROVA DISCURSIVA - CARGO 1', 'padrao_resposta'],
    ['PROVA DISCURSIVA', 'discursiva'],
    ['Caderno de provas – Cargo 5', 'prova_objetiva'],
    ['Edital nº 15 - Inclusão de candidato sub judice.', 'outro'],
] as [$d, $t]) igual(RegrasAcervo::tipo($d), $t, "tipo do arquivo: $d");
foreach ([
    ['Edital nº 1 – Abertura', 'edital_abertura'],
    ['Edital nº 3 – Retificação do edital de abertura', 'edital_retificacao'],
    ['Comunicado – Reabertura da atualização da FIP', 'edital_outro'],
    ['Edital nº 13 - Resultado final no procedimento de confirmação', 'edital_outro'],
] as [$d, $t]) igual(RegrasAcervo::tipoEdital($d), $t, "tipo do edital: $d");
igual(RegrasAcervo::statusInicial('edital_outro'), ['status' => 'ignorado', 'pdf_status' => 'ignorado'], 'resultados e convocações ficam só no catálogo');
igual(RegrasAcervo::statusInicial('edital_abertura'), ['status' => 'pendente', 'pdf_status' => 'pendente'], 'edital de abertura: PDF e texto');
igual(RegrasAcervo::statusInicial('prova_objetiva', 'video.mp4'), ['status' => 'ignorado', 'pdf_status' => 'ignorado'], 'arquivo que não é PDF fica só no catálogo');
igual(RegrasAcervo::statusInicial('discursiva'), ['status' => 'ignorado', 'pdf_status' => 'pendente'], 'discursiva: só o PDF');
foreach ([
    ['Tipo 1', 'Prova Objetiva', 'prova_objetiva'],
    ['Tipo 3', 'Prova Objetiva', 'prova_outro_tipo'],
    ['Tipo 1', 'Prova Discursiva', 'discursiva'],
    ['Gabarito Oficial Definitivo da Prova Objetiva', '', 'gabarito_definitivo'],
    ['Gabarito Oficial Preliminar da Prova Objetiva', '', 'gabarito_preliminar'],
    ['Espelhos das Questões Discursivas', '', 'padrao_resposta'],
    ['Resultado Final de Aprovados', '', 'edital_outro'],
    ['Edital (retificado em 02/04/2024)', '', 'edital_abertura'],
    ['Retificação 1', '', 'edital_retificacao'],
    ['Edital de convocação para a avaliação de títulos', '', 'edital_outro'],
] as [$r, $c, $t]) igual(RegrasAcervo::tipoFgv($r, $c), $t, "tipo FGV: $c $r");
igual([RegrasAcervo::anoFgv('tjrn2023'), RegrasAcervo::anoFgv('prefeiturademacae24'), RegrasAcervo::anoFgv('trf1')], [2023, 2024, null], 'ano pelo código da FGV');
confere(RegrasAcervo::urlPermitida('https://conhecimento.fgv.br/sites/default/files/concursos/a.pdf') && !RegrasAcervo::urlPermitida('https://conhecimento.fgv.br/user/login'), 'FGV: só arquivos públicos do portal');
foreach ([['prova-advogado-afap-2019.pdf', 'prova_objetiva'], ['gabarito-prova-advogado-afap-2019.pdf', 'gabarito'],
    ['edital-al-rn-2013-analista-e-tecnico-legislativo.pdf', 'edital_abertura'], ['26678-fcc-2013-al-rn-tecnico-legislativo-taquigrafia-prova.pdf', 'prova_objetiva'],
    ['26678-fcc-2013-al-rn-tecnico-legislativo-taquigrafia-gabarito.pdf', 'gabarito']] as [$n, $t]) igual(RegrasAcervo::tipoAgregador($n), $t, "tipo no agregador: $n");
confere(RegrasAcervo::urlPermitida('https://www.estudegratis.com.br/images/provas/prova-x.pdf') && !RegrasAcervo::urlPermitida('https://www.estudegratis.com.br/minha-conta/'), 'agregador: só os arquivos públicos de provas');
foreach ([['Provas aplicadas', 'prova_objetiva'], ['Gabarito definitivo (prova objetiva)', 'gabarito_definitivo'],
    ['Gabarito preliminar (prova objetiva)', 'gabarito_preliminar'], ['Edital nº 1 (abertura)', 'edital_abertura'],
    ['Edital nº 1 (abertura) - atualizado conforme retificações', 'edital_abertura'], ['Edital nº 2 (retificação)', 'edital_retificacao'],
    ['Resultado definitivo (prova objetiva)', 'edital_outro'], ['Análise de recursos (gabarito preliminar prova objetiva)', 'edital_outro'],
    ['Padrão definitivo de resposta (prova discursiva)', 'padrao_resposta'], ['Comunicado (local de prova)', 'edital_outro'],
    ['Edital nº 5 (convocação para a perícia)', 'edital_outro']] as [$rot, $t]) igual(RegrasAcervo::tipoQuadrix($rot), $t, "tipo Quadrix: $rot");
confere(RegrasAcervo::urlPermitida('https://anexos-r2.selecao.net.br/uploads/861/concursos/3050/anexos/x.zip') && RegrasAcervo::urlPermitida('https://anexos.cdn.selecao.net.br/uploads/861/concursos/11/anexos/y.pdf') && !RegrasAcervo::urlPermitida('https://anexos-r2.selecao.net.br/admin'), 'Quadrix: só os anexos públicos (dois CDNs)');
igual(RegrasAcervo::statusInicial('prova_objetiva', 'x.zip'), ['status' => 'pendente', 'pdf_status' => 'pendente'], 'ZIP de provas entra na fila');
igual(RegrasAcervo::statusInicial('gabarito', 'x.zip'), ['status' => 'ignorado', 'pdf_status' => 'ignorado'], 'outros ZIPs só no catálogo');
igual(RegrasAcervo::url('TST_23', '918_TST_SERVIDOR_CB1_01.PDF'), 'https://cdn.cebraspe.org.br/concursos/TST_23/arquivos/918_TST_SERVIDOR_CB1_01.PDF', 'endereço oficial do arquivo');
igual(RegrasAcervo::data('19/02/2024 15:10'), '2024-02-19 15:10:00-03', 'data do arquivo');
igual(RegrasAcervo::data('ontem'), null, 'data inválida');
confere(RegrasAcervo::urlPermitida('https://cdn.cebraspe.org.br/concursos/X/arquivos/a.pdf') && !RegrasAcervo::urlPermitida('https://cdn.cebraspe.org.br.malicioso.example/a.pdf')
    && !RegrasAcervo::urlPermitida('http://cdn.cebraspe.org.br/a.pdf'), 'só baixa do domínio oficial, por HTTPS');

$txt = str_repeat("Questão 1. Julgue o item a seguir, relativo ao princípio da legalidade. ", 200);
igual(DizTudo\Repository\AcervoRepository::descompactar(DizTudo\Repository\AcervoRepository::compactar($txt)), $txt, 'texto compactado volta igual');
confere(strlen(DizTudo\Repository\AcervoRepository::compactar($txt)) < strlen($txt) / 4, 'texto compactado ocupa bem menos');
igual(DizTudo\Infra\Pdf\ExtratorPdf::limpar("a\0b\x01c\nd\fe"), "abc\nd\fe", 'texto do PDF sem NUL e controles soltos');

// ------------------------------------------------------------------ roteador
$r = new Router();
$r->add('GET', '/estado', fn() => 'estado');
$r->add('PUT', '/estado/dados', fn() => 'dados');
$req = fn(string $m, string $c) => new Request($m, $c, [], [], [], '');
igual($r->resolver($req('PUT', '/estado/dados'))[0](), 'dados', 'rota PUT');
lanca(fn() => $r->resolver($req('GET', '/nada')), HttpException::class, 'rota inexistente');
lanca(fn() => $r->resolver($req('DELETE', '/estado')), HttpException::class, 'método não permitido');

echo $falhas ? "\n$falhas de $total testes falharam\n" : "$total testes passaram\n";
exit($falhas ? 1 : 0);
