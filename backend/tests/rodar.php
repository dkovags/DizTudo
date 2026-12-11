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
confere(is_object($valido('{"banca":"quadrix","alvo":{"modo":"realizados","banca":"quadrix","codigo":"1-crea","nome":"CREA","dias":90}}')), 'aceita concurso-alvo do acervo e banca nova');
lanca(fn() => $valido('{"alvo":{"modo":"todos","banca":"fgv"}}'), ErroValidacao::class, 'recusa modo de concurso-alvo desconhecido');
lanca(fn() => $valido('{"alvo":{"modo":"realizados","banca":"fgv","dias":5000}}'), ErroValidacao::class, 'recusa prazo de estudo fora da faixa');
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
$e = ClienteGemini::erroLimite(429, ['error' => ['code' => 429, 'status' => 'RESOURCE_EXHAUSTED', 'message' => 'You exceeded your current quota.',
    'details' => [['@type' => 'type.googleapis.com/google.rpc.QuotaFailure', 'violations' => [['quotaId' => 'GenerateRequestsPerMinutePerProjectPerModel-FreeTier']]],
        ['@type' => 'type.googleapis.com/google.rpc.RetryInfo', 'retryDelay' => '37.4s']]]]);
confere($e->sobrecarga && $e->esperarSegundos === 38 && !$e->diaria, 'Gemini 429 por minuto: espera pedida e não diária', $e->getMessage());
confere(str_contains($e->getMessage(), 'HTTP 429 RESOURCE_EXHAUSTED') && str_contains($e->getMessage(), 'PerMinute'), 'Gemini 429: mensagem traz status e cota', $e->getMessage());
$e = ClienteGemini::erroLimite(429, ['error' => ['status' => 'RESOURCE_EXHAUSTED', 'details' => [['@type' => 'type.googleapis.com/google.rpc.QuotaFailure',
    'violations' => [['quotaId' => 'GenerateRequestsPerDayPerProjectPerModel-FreeTier']]]]]]);
confere($e->diaria && $e->esperarSegundos === null && str_contains($e->getMessage(), 'cota diária'), 'Gemini 429 diário: marcado como diário', $e->getMessage());
$e = ClienteGemini::erroLimite(503, null);
confere($e->sobrecarga && !$e->diaria && str_contains($e->getMessage(), 'sobrecarregada (HTTP 503)'), 'Gemini 503 sem corpo: sobrecarga', $e->getMessage());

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
    // retificações do edital normativo sem a palavra "abertura" e publicações sobre a data das provas (migração 046)
    ['Edital nº 2 - Retificações ao Edital nº 1 – SESAU/AL, de 11 de junho de 2021', 'edital_retificacao'],
    ['Edital nº 4 - Retificação do subitem 2.2 referente ao cargo de Técnico em Radiologia - Edital nº 1', 'edital_retificacao'],
    ['Edital nº 3 - Retificação de conteúdo programático', 'edital_retificacao'],
    ['Edital nº 10 – Retificação do Cronograma Previsto – Anexo I do Edital nº 001 SEAD/SEFAZ', 'edital_retificacao'],
    ['Edital n° 2 - Retificações ', 'edital_retificacao'],
    ['Comunicado - Alteração de data', 'edital_retificacao'],
    ['Edital nº 5 – Informações das provas objetivas e data da disponibilização do link de consulta individual aos locais de realização das provas', 'edital_retificacao'],
    ['Edital nº 78 -  Adiamento da aplicação das provas objetivas', 'edital_retificacao'],
    ['Edital nº 8 – Nova data de aplicação da prova objetiva (P2) e da prova discursiva (P3) e retificação do Anexo I – Cronograma Previsto do Edital nº 1', 'edital_retificacao'],
    ['Edital nº 7 - Retificação do resultado final nas provas objetivas', 'edital_outro'],
    ['Edital nº 12 - Retificação referente ao nome de candidata', 'edital_outro'],
    ['Edital nº 7 – Retificação do subitem 4.2 do Edital nº 6', 'edital_outro'],
    ['Edital nº 20 –  Retificação da data de agendamento para assistir à prova oral', 'edital_outro'],
    ['Comunicado – Alteração da data divulgada no item 4.1 do Edital nº 8', 'edital_outro'],
    ['Edital nº 18 – Resultado final TAF, convocações e retificação', 'edital_outro'],
] as [$d, $t]) igual(RegrasAcervo::tipoEdital($d), $t, "tipo do edital: $d");
foreach ([
    ['Comunicado - Alteração do cronograma', true],
    ['Retficação do Edital nº 93 - Retificação de Data e Local de aplicação do Teste de Aptidão Física - TAF - Fulano de Tal', false],
    ['Comunicado – Remarcação das provas objetivas', true],
    ['Comunicado – Adiamento da divulgação do resultado', false],
    ['Comunicado – Nova data para pagamento da taxa de inscrição', false],
] as [$d, $t]) igual(RegrasAcervo::complementoDoEdital($d), $t, "complemento do edital: $d");
igual(RegrasAcervo::tipoIades('Comunicado - Alteração do cronograma'), 'edital_retificacao', 'IADES: alteração do cronograma vale como retificação');
igual(RegrasAcervo::tipoQuadrix('Comunicado (adiamento das provas objetivas) 03/08/2026'), 'edital_retificacao', 'Quadrix: adiamento das provas vale como retificação');
igual(RegrasAcervo::tipoIades('Prova objetiva aplicada em 17/05'), 'prova_objetiva', 'IADES: prova aplicada continua prova');
foreach ([
    ["ANEXO I – CRONOGRAMA\nData limite para pagamento 26/7/2021\nAplicação das provas objetivas 12/9/2021\nDivulgação do gabarito 14/9/2021", 2021, '2021-09-12'],
    ['8.1 As provas objetivas terão a duração de 3 horas e serão aplicadas na data provável de 12 de setembro de 2021, no turno da manhã.', 2021, '2021-09-12'],
    ['torna pública a alteração da data de aplicação das provas objetivas, de 12 de setembro para 19 de setembro de 2021.', 2021, '2021-09-19'],
    ['Onde se lê: Aplicação das provas objetivas 12/9/2021 Leia-se: Aplicação das provas objetivas 26/9/2021', 2021, '2021-09-26'],
    ['Aplicação das provas 13 e 14/11/2021', 2021, '2021-11-13'],
    ['Data provável de aplicação das provas: 5/12/21', 2021, '2021-12-05'],
    ['Aplicação da prova prática 3/10/2021', 2021, null],
    ['Aplicação das provas objetivas 12/9/2015', 2021, null],
    ['8.1 As provas objetivas serão aplicadas na data provável estabelecida no cronograma constante do Anexo I.', 2021, null],
] as [$txt, $ano, $esp]) igual(\DizTudo\Domain\RegrasEdital::dataProvaCronograma($txt, $ano), $esp, 'data da prova no edital: ' . mb_substr(str_replace("\n", ' ', $txt), 0, 60));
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
igual([RegrasAcervo::tagsAgregador('cebraspe'), RegrasAcervo::tagsAgregador('ufg'), RegrasAcervo::tagsAgregador('fcc')], [['cespe'], ['cs-ufg', 'ufg'], ['fcc']], 'tags da banca no agregador');
igual([RegrasAcervo::aceitaDoAgregador('cebraspe', 2014), RegrasAcervo::aceitaDoAgregador('cebraspe', 2015), RegrasAcervo::aceitaDoAgregador('cebraspe', null),
    RegrasAcervo::aceitaDoAgregador('vunesp', 2019), RegrasAcervo::aceitaDoAgregador('vunesp', null)], [true, false, false, true, true],
    'agregador: Cebraspe só até 2014 (o site oficial cobre de 2015 em diante); demais bancas sem corte');
confere(count(array_diff(RegrasAcervo::AGREGADOR, RegrasAcervo::BANCAS)) === 0 && count(array_diff(array_keys(RegrasAcervo::TAGS_AGREGADOR), RegrasAcervo::BANCAS)) === 0,
    'bancas do agregador e tags fazem parte das bancas do acervo');
confere(count(array_diff(RegrasAcervo::BANCAS, array_keys(\DizTudo\Domain\RegrasBackup::NOMES))) === 0, 'backup: nome de pasta para todas as bancas');
// IADES: lista e página de concurso no formato do site (rótulos "dd/mm/aaaa - descrição", PDFs em /inscricao/upload/)
igual(\DizTudo\Infra\Iades\ClienteIades::lerLista('<ul><li><a href="/inscricao/ProcessoSeletivo.aspx?id=ed5bc7ae9b">Concurso Público MTE</a></li>'
    . '<li><a href="/inscricao/ProcessoSeletivo.aspx?id=12007fe7">PMDF 2013</a></li><li><a href="/inscricao/?v=novo">Novos</a></li></ul>'),
    ['ed5bc7ae9b' => 'Concurso Público MTE', '12007fe7' => 'PMDF 2013'], 'IADES: lista de concursos');
$cIades = \DizTudo\Infra\Iades\ClienteIades::lerConcurso('<div>'
    . '<a href="https://www.iades.com.br/inscricao/upload/1370/20260702113212513.pdf">02/07/2026 - Publicação de homologação - Diário Oficial da União</a>'
    . '<a href="https://www.iades.com.br/inscricao/upload/1370/20260526194114475.pdf">25/05/2026 - Gabarito definitivo da prova objetiva.</a>'
    . '<a href="/inscricao/upload/1370/2026051894726545.pdf">18/05/2026 - Comunicado interposição de recurso contra o gabarito preliminar</a>'
    . '<a href="https://www.iades.com.br/inscricao/upload/1370/20260517143858545.pdf">17/05/2026 - Gabarito preliminar da prova objetiva.</a>'
    . '<a href="https://www.iades.com.br/inscricao/upload/1370/2026051714401460.pdf">17/05/2026 - Prova objetiva aplicada em 17/05.</a>'
    . '<a href="https://www.iades.com.br/inscricao/upload/1370/202604149190567.pdf">14/04/2026 - Edital nº 1/2026 (DOU de 14/04/2026)</a>'
    . '<a href="https://www.iades.com.br/inscricao/upload/1370/202605149190567.pdf">14/05/2026 - Edital nº 2/2026 - Retificação do Edital nº 1</a>'
    . '<a href="https://www.iades.com.br/inscricao/upload/1370/202606189190567.pdf">18/06/2026 - Edital nº 5/2026 - Convocação para apresentação</a>'
    . '<a href="https://outro.site/x.pdf">fora</a></div>');
igual(array_column($cIades, 'tipo', 'rotulo'), [
    'Publicação de homologação - Diário Oficial da União' => 'edital_outro', 'Gabarito definitivo da prova objetiva' => 'gabarito_definitivo',
    'Comunicado interposição de recurso contra o gabarito preliminar' => 'edital_outro', 'Gabarito preliminar da prova objetiva' => 'gabarito_preliminar',
    'Prova objetiva aplicada em 17/05' => 'prova_objetiva', 'Edital nº 1/2026 (DOU de 14/04/2026)' => 'edital_abertura',
    'Edital nº 2/2026 - Retificação do Edital nº 1' => 'edital_retificacao', 'Edital nº 5/2026 - Convocação para apresentação' => 'edital_outro'],
    'IADES: tipo de cada arquivo e edital de abertura (o normativo mais antigo)');
igual([$cIades[2]['url'], $cIades[4]['data']], ['https://www.iades.com.br/inscricao/upload/1370/2026051894726545.pdf', '2026-05-17 00:00:00-03'], 'IADES: endereço completo e data');
confere(RegrasAcervo::urlPermitida($cIades[4]['url']) && !RegrasAcervo::urlPermitida('https://www.iades.com.br/inscricao/Candidato.aspx'), 'IADES: só os arquivos publicados');
igual([RegrasAcervo::aceitaDoOficial('iades', 2019), RegrasAcervo::aceitaDoOficial('iades', 2020), RegrasAcervo::aceitaDoOficial('iades', null),
    RegrasAcervo::aceitaDoAgregador('iades', 2019), RegrasAcervo::aceitaDoAgregador('iades', 2020)], [false, true, true, true, false],
    'IADES: site oficial de 2020 em diante e agregador até 2019, sem repetir concursos');
// FCC: listas do site (dois links por concurso: órgão e cargos), página do concurso com os PDFs atrás do leitor de acessibilidade
igual(\DizTudo\Infra\Fcc\ClienteFcc::lerLista('<table><tr><td><a href="https://www.concursosfcc.com.br/concursos/abgfg126/index.html">ABGF - Agência Brasileira Gestora</a></td>'
    . '<td><a href="https://www.concursosfcc.com.br/concursos/abgfg126/index.html">Diversos Cargos</a></td></tr>'
    . '<tr><td><a href="/concursos/dpepb126/index.html">Defensoria Pública da Paraíba</a></td><td><a href="/concursos/dpepb126/index.html">Defensor Público</a></td></tr>'
    . '<tr><td><a href="https://www.concursosfcc.com.br/concursoAndamento.html">Em andamento</a></td></tr></table>'),
    ['abgfg126' => 'ABGF - Agência Brasileira Gestora', 'dpepb126' => 'Defensoria Pública da Paraíba – Defensor Público'], 'FCC: lista de concursos');
igual([\DizTudo\Infra\Fcc\ClienteFcc::ano('semef125'), \DizTudo\Infra\Fcc\ClienteFcc::ano('banes226'), \DizTudo\Infra\Fcc\ClienteFcc::ano('trt4r125'),
    \DizTudo\Infra\Fcc\ClienteFcc::ano('pmmaa3n8'), \DizTudo\Infra\Fcc\ClienteFcc::ano('tjuba122')], [2025, 2026, 2025, null, 2022], 'FCC: ano pelo código do concurso');
$leitor = 'https://www.concursosfcc.com.br/rybena/web/index.html?file=https://www.concursosfcc.com.br/concursos/semef125/';
$link = fn(string $arq, string $texto) => '<div class="campoLinkArquivo"><a href="' . $leitor . $arq . '" rel="nofollow"><div class="linkArquivoImagem"><img alt="x"></div>'
    . '<div class="linkArquivoTexto"> ' . $texto . ' </div></a></div>';
$cFcc = \DizTudo\Infra\Fcc\ClienteFcc::lerConcurso('<div>'
    . $link('semef125_edital_de_abertura_atualizado_20_07_26_-_ultima_versao.pdf', 'Edital nº 01/2026 - de Abertura de Inscrições')
    . $link('edital_n0_02_retificacao.pdf', 'Edital nº 02/2026 - De Retificação')
    . $link('semef125_edital_n0_03_2026__convocacao_1a_fase_-_objetivas_e_retificacao.pdf', 'Edital nº 03/2026 - De Convocação para a 1ª Fase - Provas Objetivas e Retificação')
    . $link('edital_n0_04_2026__resultado_preliminar_da_1a_fase_provas_objetivas_.pdf', 'Edital nº 04/2026 - De Resultado Preliminar 1ª Fase - Provas Objetivas')
    . $link('semef125_relatorio_alteracoes_gabaritos_atribuicao_questoes.pdf', 'Alteração de Gabarito e Atribuição de Questões')
    . $link('edital_dos_gabaritos_prova_objetiva.pdf', 'Edital nº 06/2026 - De Divulgação dos Gabaritos')
    . $link('tjba_lista_de_result_preliminar_objetiva.pdf', 'Lista de Habilitados na Prova Objetiva')
    . $link('semef125_estatistica_geral.pdf', 'Estatística Geral')
    . '<a href="https://www.concursosfcc.com.br/concursos/semef125/result/1/index.html">Resultado</a>'
    . '<a href="https://www.concursosfcc.com.br/concursos/semef125/caderno_prova_objetiva_tipo_001.pdf">Caderno de Prova Objetiva - Tipo 001</a>'
    . '<a href="https://outro.site/concursos/semef125/x.pdf">fora</a></div>');
igual(array_column($cFcc, 'tipo', 'nome_arquivo'), [
    'semef125_edital_de_abertura_atualizado_20_07_26_-_ultima_versao.pdf' => 'edital_abertura', 'edital_n0_02_retificacao.pdf' => 'edital_retificacao',
    'semef125_edital_n0_03_2026__convocacao_1a_fase_-_objetivas_e_retificacao.pdf' => 'edital_outro',
    'edital_n0_04_2026__resultado_preliminar_da_1a_fase_provas_objetivas_.pdf' => 'edital_outro',
    'semef125_relatorio_alteracoes_gabaritos_atribuicao_questoes.pdf' => 'outro', 'edital_dos_gabaritos_prova_objetiva.pdf' => 'gabarito_preliminar',
    'tjba_lista_de_result_preliminar_objetiva.pdf' => 'edital_outro', 'semef125_estatistica_geral.pdf' => 'edital_outro',
    'caderno_prova_objetiva_tipo_001.pdf' => 'prova_objetiva'], 'FCC: tipo de cada arquivo (rótulo e nome do arquivo)');
igual([$cFcc[1]['url'], $cFcc[1]['rotulo']], ['https://www.concursosfcc.com.br/concursos/semef125/edital_n0_02_retificacao.pdf', 'Edital nº 02/2026 - De Retificação'],
    'FCC: endereço do PDF tirado do leitor de acessibilidade e rótulo do link');
igual([RegrasAcervo::tipoFcc('Edital nº 01/2023 de Abertura de Inscrições', 'edital_n0_01-2023-abertura_das_inscricoes_concurso_publico_de_provas_e_titulos.pdf'),
    RegrasAcervo::tipoFcc('Edital nº 01/2026 de Abertura de Inscrições (Retificado) - Banestes'), RegrasAcervo::tipoFcc('Gabarito Definitivo - Prova Objetiva'),
    RegrasAcervo::tipoFcc('Espelho Avaliação de Títulos'), RegrasAcervo::tipoFcc('Regras de Material de Consulta - Provas Discursivas'),
    RegrasAcervo::tipoFcc('Edital nº 05/2026 - De Convocação para as Provas', 'abgfg126_edital_n0_05_concovacao_provas_objetiva_e_discursiva.pdf'),
    RegrasAcervo::tipoFcc('Edital nº 06/2026 - Divulgação das Provas e Gabaritos', 'edital_n0_6_divulgacao_dos_gabaritos__4_.pdf')],
    ['edital_abertura', 'edital_retificacao', 'gabarito_definitivo', 'edital_outro', 'edital_outro', 'edital_outro', 'edital_outro'], 'FCC: casos de borda do tipo');
confere(RegrasAcervo::urlPermitida('https://www.concursosfcc.com.br/concursos/semef125/a.pdf') && !RegrasAcervo::urlPermitida('https://www.concursosfcc.com.br/concursos/semef125/index.html')
    && !RegrasAcervo::urlPermitida('http://www.concursosfcc.com.br/concursos/semef125/a.pdf') && !RegrasAcervo::urlPermitida('https://www.concursosfcc.com.br/portal_candidato/a.pdf'),
    'FCC: só os PDFs das páginas de concurso, em https');
igual([RegrasAcervo::aceitaDoOficial('fcc', 2019), RegrasAcervo::aceitaDoOficial('fcc', 2020), RegrasAcervo::aceitaDoAgregador('fcc', 2024)], [false, true, true],
    'FCC: site oficial de 2020 em diante e agregador sem corte (as provas só vêm dele)');
// IBGP: seções da página do concurso e links de arquivo (diretos ou pelo rest/...?file=)
$cIbgp = \DizTudo\Infra\Ibgp\ClienteIbgp::lerConcurso('<div><a href="#collapseTwo">EDITAL</a>'
    . '<div><div><span>09/10/2024 EDITAL CONCURSO PBH ATIVOS</span><a href="rest/concurso/download/edital/15369/?file=site/anexos/495/00 - EDITAL CONCURSO PBH ATIVOS.pdf"></a></div></div>'
    . '<div><div><span>09/10/2024 ANEXO I - REQUISITOS</span><a href="rest/concurso/download/edital/15370/?file=site/anexos/495/01 - ANEXO I.pdf"></a></div></div>'
    . '<div><div><span>02/11/2024 EDITAL Nº 02 - RETIFICAÇÃO Nº 01</span><a href="rest/concurso/download/edital/15400/?file=site/anexos/495/RETIFICACAO 01.pdf"></a></div></div>'
    . '<a href="#collapse6">RESULTADOS</a><div><div><span>18/03/2025 RESULTADO PRELIMINAR DA 1ª ETAPA - PROVA OBJETIVA</span><a href="rest/concurso/download/edital/17453/?file=site/anexos/495/RESULTADO.pdf"></a></div></div>'
    . '<a href="#collapsegabaritos">GABARITO</a><div><div><a href="https://arquivos1.ibgpconcursos.com.br/site/anexos/495/GABARITO PRELIMINAR.pdf"></a></div></div>'
    . '<div><div><a href="https://arquivos1.ibgpconcursos.com.br/site/anexos/495/GABARITO APÓS RECURSO-.pdf"></a></div></div>'
    . '<div><div><a href="https://arquivos1.ibgpconcursos.com.br/site/anexos/495/CHAVE DE CORREÇÃO 502.pdf"></a></div></div>'
    . '<a href="#collapseProva">PROVAS</a><div><div><span>16/03/2025 PROVA OBJETIVA - ANALISTA</span><a href="https://arquivos1.ibgpconcursos.com.br/site/anexos/495/PROVA 501.pdf"></a></div></div></div>');
igual(array_column($cIbgp, 'tipo'), ['edital_abertura', 'edital_outro', 'edital_retificacao', 'edital_outro', 'gabarito_preliminar', 'gabarito_definitivo', 'padrao_resposta', 'prova_objetiva'],
    'IBGP: tipo pela seção e pelo nome do arquivo');
igual([$cIbgp[0]['url'], $cIbgp[0]['data'], $cIbgp[0]['rotulo'], $cIbgp[7]['nome_arquivo']],
    ['https://arquivos1.ibgpconcursos.com.br/site/anexos/495/00%20-%20EDITAL%20CONCURSO%20PBH%20ATIVOS.pdf', '2024-10-09 00:00:00-03', 'EDITAL CONCURSO PBH ATIVOS', '495_PROVA_501.pdf'],
    'IBGP: endereço do arquivo, data, rótulo e nome no acervo');
confere(RegrasAcervo::urlPermitida($cIbgp[4]['url']) && !RegrasAcervo::urlPermitida('https://novo.ibgpconcursos.com.br/candidato/'), 'IBGP: só os anexos publicados');
igual(array_keys(\DizTudo\Infra\Ibgp\ClienteIbgp::lerLista('<div><div><span>EDITAL Nº 01/2024 HOMOLOGADOS PBH ATIVOS</span><p><a href="concurso.jsp?cod=495">SAIBA MAIS</a></p></div></div>')), [495], 'IBGP: lista de concursos');
// AOCP: API pública de cada concurso (nome, status, datas e publicações)
$cAocp = \DizTudo\Infra\Aocp\ClienteAocp::lerConcurso(json_encode([['id' => 2538, 'nome' => 'SAD/PE - SECRETARIA DE ADMINISTRAÇÃO', 'status' => 'finalizado',
    'dataInicioInscricao' => '2026-04-08 09:00:00', 'publicacoes' => [
    ['nome' => '16/06/2026 - Edital De Homologação do Resultado Final', 'url' => 'https://arquivos-site.institutoaocp.org.br/publicacoes/6c8c.pdf'],
    ['nome' => '20/05/2026 - Gabarito Definitivo da Prova Objetiva', 'url' => 'https://arquivos-site.institutoaocp.org.br/publicacoes/aa01.pdf'],
    ['nome' => '12/05/2026 - Gabarito Preliminar da Prova Objetiva', 'url' => 'https://arquivos-site.institutoaocp.org.br/publicacoes/aa02.pdf'],
    ['nome' => '11/05/2026 - Caderno de Questões - Enfermeiro', 'url' => 'https://arquivos-site.institutoaocp.org.br/publicacoes/aa03.pdf'],
    ['nome' => '15/04/2026 - Edital de Retificação nº 01', 'url' => 'https://arquivos-site.institutoaocp.org.br/publicacoes/aa04.pdf'],
    ['nome' => '08/04/2026 - Anexo I do Edital de Abertura', 'url' => 'https://arquivos-site.institutoaocp.org.br/publicacoes/aa05.pdf'],
    ['nome' => '08/04/2026 - Edital de Abertura nº 01/2026', 'url' => 'https://arquivos-site.institutoaocp.org.br/publicacoes/aa06.pdf'],
    ['nome' => 'fora', 'url' => 'https://outro.site/a.pdf']]]], JSON_UNESCAPED_UNICODE));
igual([$cAocp['nome'], $cAocp['fase'], $cAocp['ano'], array_column($cAocp['arquivos'], 'tipo')],
    ['SAD/PE - SECRETARIA DE ADMINISTRAÇÃO', 'encerrado', 2026, ['edital_outro', 'gabarito_definitivo', 'gabarito_preliminar', 'prova_objetiva', 'edital_retificacao', 'edital_outro', 'edital_abertura']],
    'AOCP: dados do concurso e tipo de cada publicação');
igual([\DizTudo\Infra\Aocp\ClienteAocp::lerConcurso('[]'), \DizTudo\Infra\Aocp\ClienteAocp::maiorNumero('<a href="/concursos/708">a</a><a href="/concursos/99">b</a>')], [null, 708], 'AOCP: concurso inexistente e maior número da lista');
// Fundatec: publicações (data em linha própria, PDF dentro de janelagrande) e provas anteriores (POST do formulário)
$pubF = \DizTudo\Infra\Fundatec\ClienteFundatec::lerPublicacoes('<div><p>13/11/2026</p><a href="javascript:janelagrande(\'https://concursos-publicacoes.s3.amazonaws.com/1115/publico/1115_Edital_133-2026_GabaritosDefinitivos_6af7.pdf?idpub=510934\')"><span>Edital Nº 133/2026 – Divulgação do Gabarito Definitivo e Justificativas</span></a>'
    . '<p>20/10/2026</p><a href="javascript:janelagrande(\'https://concursos-publicacoes.s3.amazonaws.com/1115/publico/1115_Edital_126-2026_Gabarito_Prelim_6ad7.pdf?idpub=510555\')">Edital Nº 126/2026 – Divulgação do Gabarito Preliminar da Prova Teórico-objetiva</a>'
    . '<p>16/10/2026</p><a href="javascript:janelagrande(\'https://minha.fundatec.org.br/form\')">Formulário Online de Atendimento</a>'
    . '<p>15/09/2026</p><a href="javascript:janelagrande(\'https://concursos-publicacoes.s3.amazonaws.com/1115/publico/1115_Retif_6a9.pdf?idpub=1\')">Edital nº 102/2026 - Retificação do Edital de Abertura nº 96/2026</a>'
    . '<p>17/08/2026</p><a href="javascript:janelagrande(\'https://concursos-publicacoes.s3.amazonaws.com/1115/publico/1115_Edital_de_Abertura_6a84.pdf?idpub=509547\')">Edital de Abertura - Primeira Versão Publicada</a></div>');
igual(array_map(fn($p) => [$p['tipo'], substr((string)$p['data'], 0, 10)], $pubF), [['gabarito_definitivo', '2026-11-13'], ['gabarito_preliminar', '2026-10-20'],
    ['edital_retificacao', '2026-09-15'], ['edital_abertura', '2026-08-17']], 'Fundatec: tipo e data de cada publicação');
$provF = \DizTudo\Infra\Fundatec\ClienteFundatec::lerProvas('<form><select name="nome_prova"><option value="">Selecione um cargo</option><option value="1115.001_BASE_NS_DM_POS-PRELO.PDF">1 - Contador</option></select></form>');
igual([count($provF), $provF[0]['rotulo'], $provF[0]['url']], [1, 'Prova – 1 - Contador', \DizTudo\Infra\Fundatec\ClienteFundatec::PROVA . '1115.001_BASE_NS_DM_POS-PRELO.PDF'], 'Fundatec: provas por cargo');
confere(RegrasAcervo::urlPermitida($provF[0]['url']) && RegrasAcervo::urlPermitida($pubF[0]['url']) && !RegrasAcervo::urlPermitida('https://concursos-publicacoes.s3.amazonaws.com/x/privado/a.pdf'), 'Fundatec: só publicações e provas públicas');
confere(\DizTudo\Infra\Download\Baixador::ehCdn('https://cdn.cebraspe.org.br/concursos/x/a.pdf') && \DizTudo\Infra\Download\Baixador::ehCdn('https://concursos-publicacoes.s3.amazonaws.com/1/publico/a.pdf')
    && !\DizTudo\Infra\Download\Baixador::ehCdn('https://www.estudegratis.com.br/images/provas/a.pdf') && !\DizTudo\Infra\Download\Baixador::ehCdn('https://evil-amazonaws.com/a.pdf'),
    'download: servidores de arquivos (sem pausa, várias conexões) e sites das bancas (duas por vez)');
igual([\DizTudo\Domain\RegrasOrgaos::eventoPorCargo('fcc', 'fcc-2012-tj-pe-analista'), \DizTudo\Domain\RegrasOrgaos::eventoPorCargo('cebraspe', 'cespe-2010-stf-analista'),
    \DizTudo\Domain\RegrasOrgaos::eventoPorCargo('cebraspe', 'STF_10_ANALISTA'), \DizTudo\Domain\RegrasOrgaos::eventoPorCargo('iades', 'portal-ed5bc7ae9b'),
    \DizTudo\Domain\RegrasOrgaos::eventoPorCargo('fgv', 'tjrn-2023')], [true, true, false, false, false], 'evento por cargo: só os do agregador');
igual([\DizTudo\Domain\RegrasOrgaos::chaveConcurso('fcc', 'fcc-2012-tj-pe-analista', 10, 7, 2012), \DizTudo\Domain\RegrasOrgaos::chaveConcurso('fcc', 'fcc-2012-x', 12, null, 2012),
    \DizTudo\Domain\RegrasOrgaos::chaveConcurso('cebraspe', 'STF_10', 13, 3, 2010)], ['o:7:2012', 'e:12', 'e:13'], 'chave do concurso: cargos do mesmo órgão e ano juntos; o resto, cada evento');
$ap = fn($n, $s = null, $u = null) => array_keys(\DizTudo\Domain\RegrasOrgaos::apelidos($n, $s, $u));
igual([$ap('Tribunal de Contas do Estado da Paraíba'), $ap('TCE-PB'), $ap('Tribunal Regional do Trabalho da 3ª Região'), $ap('TRT 3ª REGIÃO')],
    [['tribunaldecontasdoestadodaparaiba', 'tcepb', 'tcpb'], ['tcepb'], ['tribunalregionaldotrabalhoda3', 'trt3'], ['trt3']], 'apelidos: nome por extenso e sigla em comum');
igual([$ap('MPE', null, 'AL'), $ap('MPE-AL'), $ap('TRE'), $ap('Supremo Tribunal Federal', 'STF'), $ap('Câmara de Belo Horizonte', null, 'MG'), $ap('Tribunal de Justiça do Estado de Pernambuco')],
    [['mpeal'], ['mpeal'], [], ['supremotribunalfederal', 'stf'], ['camaradebelohorizontemg'], ['tribunaldejusticadoestadodepernambuco', 'tjepe', 'tjpe']],
    'apelidos: UF junto da sigla, sigla ambígua sem UF descartada, órgão municipal só pelo nome');
igual(\DizTudo\Domain\RegrasQuestoes::combinarGabaritos([1, 2, 3, 4], ['definitivo' => [1 => 'A', 2 => 'X'], 'gabarito' => [3 => 'c'], 'preliminar' => [1 => 'A', 2 => 'B', 4 => 'D']]),
    [1 => ['gabarito' => 'A', 'gabarito_fonte' => 'definitivo', 'gabarito_preliminar' => 'A'], 2 => ['gabarito' => 'X', 'gabarito_fonte' => 'definitivo', 'gabarito_preliminar' => 'B'],
     3 => ['gabarito' => 'C', 'gabarito_fonte' => 'gabarito', 'gabarito_preliminar' => null], 4 => ['gabarito' => 'D', 'gabarito_fonte' => 'preliminar', 'gabarito_preliminar' => 'D']],
    'gabarito: definitivo, senão sem indicação, senão preliminar; o preliminar guardado à parte (2: anulada depois dos recursos)');
igual(array_map([\DizTudo\Domain\RegrasQuestoes::class, 'fonteDoGabarito'], ['gabarito_definitivo', 'gabarito_preliminar', 'gabarito']), ['definitivo', 'preliminar', 'gabarito'], 'gabarito: fonte pelo tipo do arquivo');
igual(array_map([\DizTudo\Domain\RegrasQuestoes::class, 'resposta'], ['a', ' C ', 'X', 'F', '', null, 'CERTO']), ['A', 'C', 'X', null, null, null, null], 'gabarito: só A a E e X, em maiúscula');
igual([$ap('2019'), $ap('123', '45')], [[], []], 'apelidos: só algarismos não identificam órgão (e não viram chave numérica)');

confere(RegrasAcervo::urlPermitida('https://www.estudegratis.com.br/images/provas/prova-x.pdf') && !RegrasAcervo::urlPermitida('https://www.estudegratis.com.br/minha-conta/'), 'agregador: só os arquivos públicos de provas');
foreach ([['Provas aplicadas', 'prova_objetiva'], ['Gabarito definitivo (prova objetiva)', 'gabarito_definitivo'],
    ['Gabarito preliminar (prova objetiva)', 'gabarito_preliminar'], ['Edital nº 1 (abertura)', 'edital_abertura'],
    ['Edital nº 1 (abertura) - atualizado conforme retificações', 'edital_abertura'], ['Edital nº 2 (retificação)', 'edital_retificacao'],
    ['Resultado definitivo (prova objetiva)', 'edital_outro'], ['Análise de recursos (gabarito preliminar prova objetiva)', 'edital_outro'],
    ['Padrão definitivo de resposta (prova discursiva)', 'padrao_resposta'], ['Comunicado (local de prova)', 'edital_outro'],
    ['Edital nº 5 (convocação para a perícia)', 'edital_outro']] as [$rot, $t]) igual(RegrasAcervo::tipoQuadrix($rot), $t, "tipo Quadrix: $rot");

// Cesgranrio (portal oficial): título da publicação + texto do link
foreach ([[['PROVAS', 'PROVA 3 - ENGENHEIRO CIVIL'], 'prova_objetiva'],
    [['Provas - 25/02/2024', 'PROVA 12 - P I - GESTÃO E LOGÍSTICA'], 'prova_objetiva'],
    [['GABARITO FINAL', 'Acesse aqui'], 'gabarito_definitivo'],
    [['GABARITOS', 'Acesse aqui'], 'gabarito_preliminar'],
    [['Gabarito Preliminar', 'Acesse o Gabarito Preliminar'], 'gabarito_preliminar'],
    [['GABARITOS APÓS RECURSO', 'GABARITO - PROVA 01'], 'gabarito_definitivo'],
    [['PADRÃO DE RESPOSTA - DISCURSIVA', 'PROVA 1 - Padrão de resposta - ARQUITETO'], 'padrao_resposta'],
    [['EDITAL Nº01/2025/NS', 'Acesse aqui'], 'edital_abertura'],
    [['EDITAL Nº 02/2024 - RETIFICAÇÃO', 'Acesse aqui'], 'edital_retificacao'],
    [['EDITAL DE CONVOCAÇÃO PARA O PROCEDIMENTO DE HETEROIDENTIFICAÇÃO', 'Acesse aqui'], 'edital_outro'],
    [['LISTAGEM FINAL - RESULTADO DO DIA 26/05/2026', 'DEMAIS CARGOS'], 'edital_outro'],
    [['RESPOSTA AOS RECURSOS - OBJETIVA', 'Acesse aqui'], 'edital_outro'],
    [['QUANTITATIVO DE INSCRITOS', 'Acesse aqui'], 'edital_outro']] as [[$ti, $ro], $t]) igual(RegrasAcervo::tipoCesgranrio($ti, $ro), $t, "tipo Cesgranrio: $ti / $ro");
confere(RegrasAcervo::urlPermitida('https://concursos.cesgranrio.org.br/media/gpoweb-prd-hibrido3/eventos/19/conteudos/a.pdf?sv=1&sig=x'), 'PDF do portal da Cesgranrio é permitido');
confere(!RegrasAcervo::urlPermitida('https://concursos.cesgranrio.org.br/portal/login?sv=1'), 'login da Cesgranrio não é permitido');
// IBFC (mesma plataforma da Quadrix)
foreach ([['Caderno de Questões', 'prova_objetiva'], ['Gabarito Preliminar', 'gabarito_preliminar'],
    ['Gabarito Pós Recurso', 'gabarito_definitivo'], ['Edital de Abertura nº 02 - Retificado', 'edital_abertura'],
    ['Retificação nº 01', 'edital_retificacao'], ['Resultado dos Recursos contra gabarito preliminar e questões da prova objetiva', 'edital_outro'],
    ['Resultado Preliminar da Prova Objetiva - Ampla Concorrência - Habilitados', 'edital_outro'],
    ['Espelho de Correção - Prova Discursiva', 'edital_outro'], ['Folha de Resposta - Prova Discursiva - Candidatos Sub Judice', 'edital_outro'],
    ['Convocação das Provas Objetiva e Discursiva', 'edital_outro']] as [$rot, $t]) igual(RegrasAcervo::tipoIbfc($rot), $t, "tipo IBFC: $rot");
// leitura da página de um concurso do IBFC (trecho real de /informacoes/465/): só anexos públicos; links do login ficam de fora
$ibfc = \DizTudo\Infra\Ibfc\ClienteIbfc::lerConcurso('<html><body><h5>Secretaria de Estado da Administração de Goiás</h5><h5>Policial Penal do Estado de Goiás</h5>'
    . '<a href="/leitor-rybena?pdf=https://anexos.cdn.selecao.net.br/uploads/747/concursos/465/anexos/c84b687f.pdf"></a>'
    . '<a href="https://anexos.cdn.selecao.net.br/uploads/747/concursos/465/anexos/c84b687f.pdf">Retificação nº 04 12/05/2025</a>'
    . '<a href="https://anexos.cdn.selecao.net.br/uploads/747/concursos/465/anexos/ebaffb4d.pdf">Edital de Abertura nº 02 - Retificado 02/07/2024</a>'
    . '<a href="https://anexos.cdn.selecao.net.br/uploads/747/concursos/290/anexos/iPUarkvzko485">Edital nº 131 – Cumprimento de Decisão Judicial 12/04/2023</a>'
    . '<a href="https://concursos.ibfc.org.br/login/?redir=%2Fpainel">Caderno de Questões 15/09/2024</a></body></html>', 465);
igual($ibfc['nome'], 'Secretaria de Estado da Administração de Goiás – Policial Penal do Estado de Goiás', 'IBFC: nome do concurso');
igual(array_column($ibfc['arquivos'], 'tipo'), ['edital_retificacao', 'edital_abertura', 'edital_outro'], 'IBFC: anexos públicos e tipos');
igual($ibfc['arquivos'][1]['data'], RegrasAcervo::data('02/07/2024'), 'IBFC: data do anexo');
igual($ibfc['arquivos'][2]['nome_arquivo'], 'iPUarkvzko485.pdf', 'IBFC: anexo antigo sem extensão vira .pdf');
// leitura da API da Cesgranrio (formato real de /api/PortalEventoConteudos/publico/19)
$cg = \DizTudo\Infra\Cesgranrio\ClienteCesgranrio::lerArquivos(['success' => true, 'data' => [
    ['titulo' => 'PROVAS', 'texto' => '<a href="https://concursos.cesgranrio.org.br/media/x/eventos/19/conteudos/aa.pdf?sv=2025&amp;sig=z" target="_blank">PROVA 1 - ARQUITETO</a><br><a href="https://concursos.cesgranrio.org.br/media/x/eventos/19/conteudos/bb.pdf?sv=2025&amp;sig=z">PROVA 2 - ENGENHEIRO ELETRICISTA</a>'],
    ['titulo' => 'GABARITO FINAL', 'texto' => '<a href="https://concursos.cesgranrio.org.br/media/x/eventos/19/conteudos/cc.pdf?sv=2025&sig=z">Acesse aqui</a>'],
    ['titulo' => 'RESULTADO DO DIA 26/05/2026', 'texto' => '<a href="https://concursos.cesgranrio.org.br/portal/login?sv=2025">Acesse aqui</a>'],
    ['titulo' => 'LISTAGEM FINAL - RESULTADO DO DIA 26/05/2026', 'texto' => '<a href="https://concursos.cesgranrio.org.br/media/x/eventos/19/conteudos/dd.pdf?sv=2025">DEMAIS CARGOS</a>']]]);
igual(array_column($cg, 'tipo'), ['prova_objetiva', 'prova_objetiva', 'gabarito_definitivo', 'edital_outro'], 'Cesgranrio: tipos dos PDFs e login de fora');
igual($cg[0]['nome_arquivo'], 'aa.pdf', 'Cesgranrio: nome do arquivo sem a assinatura');
confere(str_contains($cg[0]['url'], '&sig=z'), 'Cesgranrio: endereço assinado preservado e decodificado');
igual($cg[3]['data'], RegrasAcervo::data('26/05/2026'), 'Cesgranrio: data pelo título');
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

// consulta do acervo pela interface
use DizTudo\Domain\RegrasConsultaAcervo as RCA;
igual(RCA::filtros(['situacao' => 'realizados', 'banca' => 'fgv', 'orgao' => '  Tribunal   de Justiça ', 'pagina' => '3'])['orgao'], 'Tribunal de Justiça', 'consulta: filtro com espaços normalizado');
igual(RCA::filtros([])['situacao'], 'abertos', 'consulta: abertos por padrão');
lanca(fn() => RCA::filtros(['situacao' => 'todos']), \DizTudo\Domain\ErroValidacao::class, 'consulta: situação inválida');
lanca(fn() => RCA::filtros(['banca' => 'xyz']), \DizTudo\Domain\ErroValidacao::class, 'consulta: banca desconhecida');
lanca(fn() => RCA::filtros(['cargo' => str_repeat('a', 81)]), \DizTudo\Domain\ErroValidacao::class, 'consulta: filtro longo demais');
igual(RCA::palavras('Analista Judiciário 100% a'), ['%analista%', '%judiciario%', '%100!%%'], 'consulta: palavras sem acento, curinga escapado e palavra de 1 letra ignorada');
igual(RCA::cargos('Provas aplicadas – Analista Técnico || PROVA OBJETIVA || PROVA 3 - ENGENHEIRO CIVIL || Caderno de provas - Conhecimentos Básicos - cargo 2: analista judiciário (Superampliada) || Caderno de provas - Conhecimentos Básicos - cargos 1 e 4 || Acesse aqui'),
    ['Analista Técnico', 'ENGENHEIRO CIVIL', 'analista judiciário'], 'consulta: cargos tirados das descrições das provas');

// questões: separação dos cadernos e classificação
use DizTudo\Domain\RegrasQuestoes as RQ;
$ce = RQ::separar('cebraspe', file_get_contents(__DIR__ . '/amostras/cebraspe.txt'));
igual(array_column($ce, 'n'), [1, 2, 3, 4, 5, 6], 'Cebraspe: itens em sequência, sem confundir "2026" no meio do texto');
confere(str_starts_with($ce[0]['contexto'], 'Julgue os itens a seguir, relativos ao texto CB2A1') && str_starts_with($ce[2]['contexto'], 'Em relação a aspectos linguísticos')
    && str_starts_with($ce[4]['contexto'], 'No que diz respeito ao sistema operacional Windows'), 'Cebraspe: cada item com o comando que o antecede');
confere(!str_contains($ce[2]['texto'], 'CEBRASPE') && !str_contains($ce[5]['texto'], 'Espaço livre'), 'Cebraspe: cabeçalho de página e "Espaço livre" fora do texto');
$me = RQ::separar('fgv', file_get_contents(__DIR__ . '/amostras/fgv.txt'));
igual(array_column($me, 'n'), [1, 2, 3, 4], 'múltipla escolha: número sozinho na linha ou com ponto');
igual(array_column($me, 'contexto'), ['Língua Portuguesa', 'Língua Portuguesa', 'Direito Constitucional', 'Direito Constitucional'], 'múltipla escolha: título da seção vira contexto');
confere(!str_contains($me[1]['texto'], 'Direito Constitucional'), 'múltipla escolha: título da próxima seção não entra na questão anterior');
igual(RQ::hash('O  texto, igual!'), RQ::hash('o texto igual'), 'hash ignora pontuação, espaços e maiúsculas');
$p = RQ::prompt('cebraspe', $ce);
confere(str_contains($p, 'p09=Crase') && str_contains($p, '[contexto: Julgue os itens') && substr_count($p, '[contexto:') === 3, 'pedido à IA com os códigos e cada comando uma vez');
igual(RQ::lerClassificacao(RQ::json("```json\n[{\"n\":1,\"d\":\"por\",\"a\":\"p01\"},{\"n\":2,\"d\":\"con\",\"a\":\"p01\"},{\"n\":9,\"d\":\"por\"},{\"n\":3,\"d\":\"xxx\"}]\n```"), [1, 2, 3]),
    [1 => ['disciplina' => 'por', 'assunto' => 'p01'], 2 => ['disciplina' => 'con', 'assunto' => null]], 'resposta da IA conferida: só códigos válidos e assunto da disciplina certa');
igual(RCA::filtrosIncidencia(['banca' => 'fgv', 'anos' => '5', 'disciplina' => 'adm'], 2026), ['banca' => 'fgv', 'anos' => 5, 'desde' => 2022, 'disciplina' => 'adm', 'bloco' => null], 'incidência: últimos 5 anos a partir do ano atual');
lanca(fn() => RCA::filtrosIncidencia(['banca' => 'fgv', 'anos' => '4'], 2026), \DizTudo\Domain\ErroValidacao::class, 'incidência: período fora da lista');
igual(RCA::filtrosResumo('orgaos', ['banca' => 'fcc', 'orgao' => '12', 'cargo' => 'x']), ['tipo' => 'orgaos', 'banca' => 'fcc', 'orgao' => 12, 'cargo' => null, 'disciplina' => null, 'busca' => null], 'resumo por órgão: o cargo é ignorado');
igual(RCA::filtrosResumo('cargos', ['busca' => '  analista ']), ['tipo' => 'cargos', 'banca' => null, 'orgao' => null, 'cargo' => null, 'disciplina' => null, 'busca' => 'analista'], 'resumo por cargo: lista com busca, todas as bancas');
lanca(fn() => RCA::filtrosResumo('estado', []), \DizTudo\Domain\ErroValidacao::class, 'resumo: tipo fora da lista');
lanca(fn() => RCA::filtrosResumo('orgaos', ['orgao' => '1;drop']), \DizTudo\Domain\ErroValidacao::class, 'resumo: órgão não numérico');
lanca(fn() => RCA::filtrosResumo('editais', ['disciplina' => "por' or 1=1"]), \DizTudo\Domain\ErroValidacao::class, 'resumo: disciplina inválida');
lanca(fn() => RCA::filtrosIncidencia([], 2026), \DizTudo\Domain\ErroValidacao::class, 'incidência: banca obrigatória');

// gabaritos e caderno
$gf = RQ::lerGabarito(file_get_contents(__DIR__ . '/amostras/gabarito_fgv.txt'));
confere(count($gf) === 1 && count($gf[0]['respostas']) === 40 && $gf[0]['respostas'][1] === 'A' && $gf[0]['respostas'][40] === 'A' && str_contains($gf[0]['titulo'], 'Tipo 1'), 'gabarito FGV: tabela de números e letras, com o título da seção');
$gc = RQ::lerGabarito(file_get_contents(__DIR__ . '/amostras/gabarito_cebraspe_itens.txt'));
confere(count($gc[0]['respostas']) === 20 && $gc[0]['respostas'][1] === 'C' && $gc[0]['respostas'][2] === 'E' && str_contains($gc[0]['titulo'], 'CARGO 1'), 'gabarito Cebraspe recente: "12 CORRETO | item"');
$gt = RQ::lerGabarito(file_get_contents(__DIR__ . '/amostras/gabarito_cebraspe_tabela.txt'));
confere(count($gt[0]['respostas']) === 25 && $gt[0]['respostas'][5] === 'X', 'gabarito Cebraspe em tabela, com anulada');
// grade da Cebraspe de 2025 em diante: colunas que sobram preenchidas com 0 nos números e nas respostas
$g0 = RQ::lerGabarito("1 2 3 4 5 6 7 8 9 10\nE C E C X E E C E E\n11 12 13 14 15 16 17 18 19 20\nC C E 0 0 0 0 0 0 0\n0 0 0 0 0 0 0 0 0 0\n0 0 0 0 0 0 0 0 0 0\n");
igual([count($g0[0]['respostas'] ?? []), $g0[0]['respostas'][5] ?? null, $g0[0]['respostas'][13] ?? null, isset($g0[0]['respostas'][14])], [13, 'X', 'E', false], 'gabarito Cebraspe com colunas preenchidas por zero');
$secs = [];
foreach ([[$gf, 'Gabarito Oficial Definitivo'], [$gc, 'PROVA E GABARITO DEFINITIVO – CONHECIMENTOS ESPECÍFICOS – CARGO 1'], [$gt, 'GABARITO DEFINITIVO – CARGO 2']] as [$g, $rot]) foreach ($g as $x) $secs[] = $x + ['rotulo' => $rot];
igual(RQ::parearGabarito('CADERNO DE PROVAS – CONHECIMENTOS ESPECÍFICOS – CARGO 1', range(1, 20), true, $secs), $gc[0]['respostas'], 'pareamento pelo rótulo: cargo 1 com o gabarito do cargo 1');
igual(RQ::parearGabarito('Caderno de provas - cargo 2: analista judiciário', range(1, 25), true, $secs), $gt[0]['respostas'], 'pareamento pelo rótulo: cargo 2');
igual(RQ::parearGabarito('Tipo 1 – estagio-mp-ba-tipo-1', range(1, 40), false, $secs), $gf[0]['respostas'], 'pareamento por tipo de resposta (letras)');
igual(RQ::parearGabarito('Caderno - cargo 9', range(1, 90), true, $secs), null, 'sem gabarito que cubra o caderno: nenhum');
// conferência das cópias no Drive
$inv = ['D/a.pdf' => ['id' => 'x1', 'tamanho' => 10, 'md5' => 'm1', 'travado' => true], 'D/b.pdf' => ['id' => 'x2', 'tamanho' => 10, 'md5' => 'm2', 'travado' => false],
    'D/c.pdf' => ['id' => 'x3', 'tamanho' => 99, 'md5' => 'm3', 'travado' => false], 'D/d.pdf' => ['id' => 'x4', 'tamanho' => 10, 'md5' => 'outro', 'travado' => false],
    'D/e.pdf' => ['id' => 'x5', 'tamanho' => 10, 'md5' => 'm5', 'travado' => false]];
$cop = [['arquivo_id' => 1, 'caminho' => 'D/a.pdf', 'bytes' => 10, 'md5' => 'm1'], ['arquivo_id' => 2, 'caminho' => 'D/b.pdf', 'bytes' => 10, 'md5' => 'm2'],
    ['arquivo_id' => 3, 'caminho' => 'D/c.pdf', 'bytes' => 10, 'md5' => 'm3'], ['arquivo_id' => 4, 'caminho' => 'D/d.pdf', 'bytes' => 10, 'md5' => 'm4'],
    ['arquivo_id' => 5, 'caminho' => 'D/e.pdf', 'bytes' => 10, 'md5' => null], ['arquivo_id' => 6, 'caminho' => 'D/sumiu.pdf', 'bytes' => 10, 'md5' => 'm6']];
$cf = \DizTudo\Domain\RegrasBackup::conferir($cop, $inv);
igual($cf['recopiar'], ['3' => 'tamanho diferente no Drive', '4' => 'conteúdo diferente no Drive', '6' => 'ausente no Drive'], 'conferência: faltando, tamanho e MD5 diferentes voltam para a fila');
igual(array_map('strval', array_keys($cf['ok'])), ['1', '2'], 'conferência: íntegras');
igual($cf['travar'], ['x2' => '2'], 'conferência: só a íntegra sem trava é travada');
igual(array_map('strval', array_keys($cf['sem_md5'])), ['5'], 'conferência: cópia antiga sem MD5 vai para a conferência pelo original');

// Cesgranrio: pares "número - letra" na linha, básicos uma vez e específicos por prova, colunas lado a lado
$gz = RQ::lerGabarito(file_get_contents(__DIR__ . '/amostras/gabarito_cesgranrio.txt'));
$cobre = array_map(fn($s) => min(array_keys($s['respostas'])) . '-' . max(array_keys($s['respostas'])), $gz);
igual($cobre, ['1-30', '16-30', '1-30', '1-20'], 'gabarito em pares: prova 1 inteira, específicos da prova 2, prova 2 completada com os básicos, colunas sem reinício');
igual([$gz[0]['respostas'][30], $gz[0]['respostas'][26], $gz[3]['respostas'][20], $gz[3]['respostas'][11]], ['X', 'A', 'X', 'D'], 'gabarito em pares: anulada vira X, barra separa pares, colunas lidas');
igual([$gz[2]['respostas'][1], $gz[2]['respostas'][16]], ['E', 'C'], 'gabarito em pares: versão completa junta os básicos da prova 1 com os específicos da prova 2');
confere(str_contains($gz[0]['titulo'], 'ARQUITETO') && str_contains($gz[2]['titulo'], 'ENGENHEIRO CIVIL') && !str_contains($gz[2]['titulo'], 'ARQUITETO'), 'gabarito em pares: título de cada prova, sem o da prova anterior');
$secsZ = array_map(fn($s) => $s + ['rotulo' => 'GABARITO DEFINITIVO'], $gz);
igual(RQ::parearGabarito('PROVA 2 - ENGENHEIRO CIVIL', range(1, 30), false, $secsZ), $gz[2]['respostas'], 'gabarito em pares: caderno da prova 2 pareado com a versão completa');
igual(RQ::cotas(10, ['p01' => 0.5, 'p09' => 0.3, 'p11' => 0.2, 'p04' => 0.0], ['p01' => 20, 'p09' => 2, 'p11' => 5, 'p04' => 3]), ['p01' => 5, 'p09' => 2, 'p11' => 2, 'p04' => 1], 'cotas: proporcionais ao peso, ao menos uma por assunto disponível');
igual(array_sum(RQ::cotas(10, [], ['a' => 2, 'b' => 2])), 4, 'cotas: não passa das candidatas disponíveis');
$fc = RCA::filtrosCaderno(['banca' => 'fgv', 'disciplina' => 'adm', 'n' => '500', 'anos' => '3'], 2026);
confere($fc['n'] === 60 && $fc['desde'] === 2024 && $fc['criterio'] === 'assuntos', 'caderno: quantidade limitada e critério padrão por assuntos');
lanca(fn() => RCA::filtrosCaderno(['banca' => 'fgv', 'disciplina' => 'inf'], 2026), \DizTudo\Domain\ErroValidacao::class, 'caderno: só disciplinas do piloto');
lanca(fn() => RCA::filtrosCaderno(['banca' => 'fgv', 'disciplina' => 'adm', 'assunto' => 'p01'], 2026), \DizTudo\Domain\ErroValidacao::class, 'caderno: assunto de outra disciplina');

// ------------------------------------------------------------------ backup dos PDFs (Dropbox)
use DizTudo\Domain\RegrasBackup as RB;
$arq = fn(array $x) => $x + ['banca' => 'fcc', 'tipo' => 'prova_objetiva', 'evento' => 'prova-advogado-x-2018', 'ano' => '2018',
    'nome' => 'Advogado - X - SP - 2018', 'nome_arquivo' => 'prova-advogado-x-2018.pdf', 'objeto' => 'fcc/prova-advogado-x-2018/prova-advogado-x-2018.pdf', 'repetido' => 'f'];
igual(RB::caminho('/DizTudo', $arq([])), '/DizTudo/Provas e Gabaritos/FCC/2018 - Advogado - X - SP - 2018/Provas/prova-advogado-x-2018.pdf', 'backup: prova vai para Provas e Gabaritos, pasta "ano - concurso", subpasta Provas');
igual(RB::caminho('/DizTudo/', $arq(['banca' => 'cebraspe', 'tipo' => 'edital_abertura', 'nome' => 'TJ CE 25 NOTÁRIOS', 'evento' => 'TJ_CE_25', 'ano' => '2025', 'nome_arquivo' => 'Ed_1.pdf'])),
    '/DizTudo/Editais/Cebraspe/2025 - TJ CE 25 NOTÁRIOS/Ed_1.pdf', 'backup: edital vai para Editais, acentos mantidos');
igual(RB::caminho('/DizTudo', $arq(['repetido' => 't', 'evento' => 'prova-advogado-x-2018-3'])), '/DizTudo/Provas e Gabaritos/FCC/2018 - Advogado - X - SP - 2018 (prova-advogado-x-2018-3)/Provas/prova-advogado-x-2018.pdf',
    'backup: concurso com mesmo ano e nome leva o código na pasta');
igual(RB::caminho('/DizTudo', $arq(['nome' => null, 'ano' => null, 'nome_arquivo' => null, 'objeto' => 'quadrix/2265-cfp/91a7.zip', 'banca' => 'quadrix', 'evento' => '2265-cfp'])),
    '/DizTudo/Provas e Gabaritos/Quadrix/Sem ano - 2265-cfp/Provas/91a7.zip', 'backup: sem nome nem ano, usa o código; zip mantém a extensão');
igual(RB::caminho('/DizTudo', $arq(['nome' => 'Edital: "Retificação" 1/2024 <final>?', 'nome_arquivo' => 'edital'])), '/DizTudo/Provas e Gabaritos/FCC/2018 - Edital Retificação 1 2024 final/Provas/edital.pdf',
    'backup: caracteres proibidos saem e o arquivo sem extensão ganha .pdf');
confere(mb_strlen(basename(dirname(RB::caminho('/D', $arq(['nome' => str_repeat('Concurso muito longo ', 20)]))))) <= 120, 'backup: nome da pasta limitado');
igual(RB::comId('/D/x/prova.pdf', '42'), '/D/x/prova [42].pdf', 'backup: colisão desfeita com o id antes da extensão');
igual(RB::caminho('/DizTudo', $arq(['tipo' => 'gabarito_definitivo', 'nome_arquivo' => 'gab.pdf'])), '/DizTudo/Provas e Gabaritos/FCC/2018 - Advogado - X - SP - 2018/Gabaritos/gab.pdf', 'backup: gabarito na subpasta Gabaritos');
igual(RB::caminho('/DizTudo', $arq(['tipo' => 'padrao_resposta', 'nome_arquivo' => 'pr.pdf'])), '/DizTudo/Provas e Gabaritos/FCC/2018 - Advogado - X - SP - 2018/Gabaritos/pr.pdf', 'backup: padrão de resposta junto dos gabaritos');
$argDbx = \DizTudo\Infra\Backup\ClienteDropbox::argumento(['path' => '/DizTudo/Editais/Cebraspe/2025 - NOTÁRIOS/a.pdf']);
confere(!preg_match('/[^\x20-\x7E]/', $argDbx) && str_contains($argDbx, 'NOT\\u00c1RIOS') && str_contains($argDbx, '/DizTudo/'), 'backup: cabeçalho do Dropbox só com ASCII', $argDbx);

// envio com banco, armazenamento e Dropbox de mentira
$bancoFalso = new class implements \DizTudo\Infra\Db\Database {
    public array $lotes = []; public array $escritas = []; public array $ocupados = [];
    public function query(string $sql, array $params = []): array {
        if (str_contains($sql, 'jsonb_to_recordset')) {   // caminhos ocupados do lote
            return array_values(array_map(fn($x) => ['i' => $x['i']], array_filter(json_decode($params[0], true), fn($x) => in_array(mb_strtolower($x['c']), $this->ocupados, true))));
        }
        return array_shift($this->lotes) ?? [];
    }
    public function one(string $sql, array $params = []): ?array { return in_array(mb_strtolower($params[1]), $this->ocupados, true) ? ['x' => '1'] : null; }
    public function execute(string $sql, array $params = []): void { $this->escritas[] = [str_contains($sql, "'falha'") ? 'falha' : 'ok', $params]; }
    public function transaction(callable $fn): mixed { return $fn(); }
};
$s3Falso = new class { public function ler(string $o): string { if (str_contains($o, 'some')) throw new \RuntimeException('armazenamento não entregou'); return "%PDF $o"; } };
$dbxFalso = new class implements \DizTudo\Infra\Backup\DestinoBackup {
    public array $enviados = []; public bool $semEspaco = false;
    public function nome(): string { return 'dropbox'; }
    public function enviar(string $c, string $corpo): void {
        if ($this->semEspaco) throw new \DizTudo\Infra\Backup\ErroBackup('Dropbox (409): path/insufficient_space/', true);
        $this->enviados[$c] = $corpo;
    }
    public int $lotes = 0;
    public function enviarVarios(array $arquivos, int $simultaneos = 6): array {
        $this->lotes++;
        $r = [];
        foreach ($arquivos as $c => $corpo) { $this->enviar($c, $corpo); $r[$c] = null; }
        return $r;
    }
    public array $movidos = [];
    public function mover(string $de, string $para): bool { if (str_contains($de, 'sumiu')) return false; $this->movidos[$de] = $para; return true; }
};
$bancoFalso->lotes = [[
    $arq(['id' => '1']),
    $arq(['id' => '2', 'objeto' => 'fcc/x/some.pdf', 'nome_arquivo' => 'some.pdf']),
    $arq(['id' => '3', 'nome_arquivo' => 'outra.pdf', 'objeto' => 'fcc/y/outra.pdf']),
    $arq(['id' => '4', 'banca' => 'fgv', 'deposito' => '2']),
]];
$bancoFalso->ocupados = [strtolower('/DizTudo/Provas e Gabaritos/FCC/2018 - Advogado - X - SP - 2018/Provas/outra.pdf')];
$rb = (new \DizTudo\Application\BackupService(new \DizTudo\Repository\BackupRepository($bancoFalso)))
    ->executar($dbxFalso, ['fcc' => [1 => $s3Falso]], '/DizTudo', 60, fn() => null);
igual([$rb['enviados'], $rb['falhas'], $rb['pendentes'], $rb['parou']], [2, 2, false, null], 'backup: envia o que dá, registra as falhas e termina a fila');
confere(isset($dbxFalso->enviados['/DizTudo/Provas e Gabaritos/FCC/2018 - Advogado - X - SP - 2018/Provas/outra [3].pdf']), 'backup: caminho já usado por outro arquivo ganha o id');
$regs = [];
foreach ($bancoFalso->escritas as [$tipoE, $pE]) {
    if ($tipoE === 'falha') { $regs[] = 'falha:' . $pE[0]; continue; }
    for ($k = 0; $k < count($pE); $k += 6) $regs[] = 'ok:' . $pE[$k];   // id, destino, caminho, bytes, md5, travado
}
sort($regs);
igual($regs, ['falha:2', 'falha:4', 'ok:1', 'ok:3'], 'backup: registro de cada arquivo (depósito ausente vira falha)');
igual($dbxFalso->lotes, 1, 'backup: os arquivos do lote vão num envio só');
$dbxFalso->semEspaco = true;
$bancoFalso->lotes = [[$arq(['id' => '5'])], [$arq(['id' => '6'])]];
$bancoFalso->escritas = [];
$rb = (new \DizTudo\Application\BackupService(new \DizTudo\Repository\BackupRepository($bancoFalso)))
    ->executar($dbxFalso, ['fcc' => [1 => $s3Falso]], '/DizTudo', 60, fn() => null);
confere($rb['parou'] !== null && $rb['enviados'] === 0 && $bancoFalso->escritas === [], 'backup: sem espaço no Dropbox, para tudo sem marcar falha nos arquivos');
$dbxFalso->semEspaco = false;
$bancoFalso->escritas = [];
$antigo = '/DizTudo/Provas e Gabaritos/FCC/2018 - Advogado - X - SP - 2018/';
$bancoFalso->lotes = [[
    $arq(['id' => '40', 'caminho' => $antigo . 'prova-advogado-x-2018.pdf']),
    $arq(['id' => '41', 'tipo' => 'gabarito', 'nome_arquivo' => 'gab.pdf', 'caminho' => $antigo . 'gab [41].pdf']),
    $arq(['id' => '42', 'nome_arquivo' => 'sumiu.pdf', 'caminho' => $antigo . 'sumiu.pdf']),
]];
$re = (new \DizTudo\Application\BackupService(new \DizTudo\Repository\BackupRepository($bancoFalso)))->reorganizar($dbxFalso, '/DizTudo', 60, fn() => null);
igual([$re['movidos'], $re['reenviar'], $re['restam']], [2, 1, false], 'reorganização: move o que existe e devolve à fila o que sumiu');
igual($dbxFalso->movidos, [$antigo . 'prova-advogado-x-2018.pdf' => $antigo . 'Provas/prova-advogado-x-2018.pdf', $antigo . 'gab [41].pdf' => $antigo . 'Gabaritos/gab [41].pdf'],
    'reorganização: provas e gabaritos nas subpastas, mantendo o id de uma colisão');
igual(array_map(fn($e) => str_starts_with($e[1][0], '/') ? 'caminho' : 'esquecer:' . $e[1][0], $bancoFalso->escritas), ['caminho', 'caminho', 'esquecer:42'], 'reorganização: atualiza o caminho no banco');

// ------------------------------------------------------------------ categoria de cada arquivo (mesma regra do banco, migração 013)
igual(array_count_values(RegrasAcervo::CATEGORIAS), ['edital' => 3, 'prova' => 3, 'gabarito' => 4, 'outro' => 1], 'categorias: 11 tipos em edital, prova, gabarito e outro');
igual([RegrasAcervo::categoria('padrao_resposta'), RegrasAcervo::categoria('discursiva'), RegrasAcervo::categoria('gabarito'), RegrasAcervo::categoria('tipo_inventado')],
    ['gabarito', 'prova', 'gabarito', 'outro'], 'categorias: padrão de resposta é gabarito, discursiva é prova, desconhecido é outro');
foreach (['Edital de abertura', 'Prova objetiva - Cargo 1', 'Gabarito definitivo', 'Gabarito preliminar', 'Padrão de resposta', 'Prova discursiva', 'Resultado final'] as $d) {
    confere(isset(RegrasAcervo::CATEGORIAS[RegrasAcervo::tipo($d)]), "categorias: o tipo de \"$d\" está na lista fechada", RegrasAcervo::tipo($d));
}
$sql013 = file_get_contents(__DIR__ . '/../migrations/013_acervo_categoria.sql');
foreach (RegrasAcervo::CATEGORIAS as $tipoC => $catC) confere(str_contains($sql013, "'$tipoC'"), "categorias: $tipoC também na migração 013");

// ------------------------------------------------------------------ texto extraído no armazenamento (S3), ao lado do PDF
use DizTudo\Repository\AcervoRepository as AR;
$s3Mem = new class { public array $obj = []; public bool $corromper = false; public int $gravacoes = 0;
    public function guardar(string $k, string $c, string $t = ''): void { $this->gravacoes++; $this->obj[$k] = $this->corromper ? gzencode('outro') : $c; }
    public function ler(string $k): string { if (!isset($this->obj[$k])) throw new \RuntimeException('não existe'); return $this->obj[$k]; } };
$bancoT = new class implements \DizTudo\Infra\Db\Database {
    public array $linhas = []; public array $escritas = []; public array $lotes = [];
    public function query(string $sql, array $p = []): array { return array_shift($this->lotes) ?? []; }
    public function one(string $sql, array $p = []): ?array { return $this->linhas[$p[0]] ?? null; }
    public function execute(string $sql, array $p = []): void { $this->escritas[] = [$sql, $p]; }
    public function transaction(callable $fn): mixed { return $fn(); } };
$repoT = new AR($bancoT);
$repoT->usarArmazenamento(['fgv' => [1 => $s3Mem]]);
$bancoT->linhas['7'] = ['banca' => 'fgv', 'tipo' => 'prova_objetiva', 'objeto' => 'fgv/pmerj24/prova.pdf', 'deposito' => '1', 'documento' => '70'];
$repoT->gravarTexto('7', 'Questão 1 – texto da prova', 12, 1000, 'abc');
confere(gzdecode($s3Mem->obj['fgv/pmerj24/prova.pdf.txt.gz'] ?? '') === 'Questão 1 – texto da prova'
    && str_contains($bancoT->escritas[0][0], 'documentos set texto_armazenado = true') && $bancoT->escritas[0][1] === [12, '70']
    && str_contains($bancoT->escritas[1][0], "fila_texto") && count($bancoT->escritas) === 2,
    'texto novo de prova vai para o armazenamento (gzip), marcado no documento, sem cópia no banco');
$bancoT->escritas = [];
$bancoT->linhas['8'] = ['banca' => 'fgv', 'tipo' => 'edital_abertura', 'objeto' => 'fgv/pmerj24/edital.pdf', 'deposito' => '1', 'documento' => '80'];
$repoT->gravarTexto('8', 'Conteúdo programático', 40, 9000, 'def');
confere(gzdecode($s3Mem->obj['fgv/pmerj24/edital.pdf.txt.gz'] ?? '') === 'Conteúdo programático', 'texto de edital também vai para o armazenamento (padrão)');
$bancoT->escritas = [];
$repoEd = new AR($bancoT);
$repoEd->usarArmazenamento(['fgv' => [1 => $s3Mem]], false);
$bancoT->linhas['8'] = ['banca' => 'fgv', 'tipo' => 'edital_retificacao', 'objeto' => 'fgv/pmerj24/retif.pdf', 'deposito' => '1', 'documento' => '81'];
$repoEd->gravarTexto('8', 'Retificação', 2, 900, 'def');
confere(!isset($s3Mem->obj['fgv/pmerj24/retif.pdf.txt.gz']) && str_contains($bancoT->escritas[0][0], "texto_gz = decode("), 'com editais_no_armazenamento = false, o edital fica no banco');
$bancoT->escritas = [];
$bancoT->linhas['9'] = ['banca' => 'fgv', 'tipo' => 'prova_objetiva', 'objeto' => null, 'deposito' => null, 'documento' => null];
$repoT->gravarTexto('9', 'Prova sem PDF guardado', 3, 10, 'g');
confere(str_contains($bancoT->escritas[0][0], "texto_gz = decode("), 'sem PDF guardado, o texto fica no banco');
// leitura
$bancoT->linhas['7'] = ['banca' => 'fgv', 'objeto' => 'fgv/pmerj24/prova.pdf', 'deposito' => '1', 'texto_armazenado' => 't', 'texto' => null, 'gz' => null];
igual($repoT->texto('7'), 'Questão 1 – texto da prova', 'leitura do texto no armazenamento');
$bancoT->linhas['10'] = ['banca' => 'fgv', 'objeto' => 'fgv/x/sumiu.pdf', 'deposito' => '1', 'texto_armazenado' => 't', 'texto' => null, 'gz' => AR::compactar('cópia antiga')];
igual($repoT->texto('10'), 'cópia antiga', 'armazenamento falhou: usa a cópia que ainda está no banco');
$bancoT->linhas['11'] = ['banca' => 'fgv', 'objeto' => 'fgv/x/a.pdf', 'deposito' => '1', 'texto_armazenado' => 'f', 'texto' => 'texto puro antigo', 'gz' => null];
igual($repoT->texto('11'), 'texto puro antigo', 'texto ainda não migrado: lido do banco');
// migração
$bancoT->escritas = [];
$bancoT->lotes = [[
    ['id' => '20', 'documento' => '5', 'banca' => 'fgv', 'objeto' => 'fgv/e/edital.pdf', 'deposito' => '1', 'texto' => null, 'gz' => AR::compactar('edital repetido')],
    ['id' => '21', 'documento' => '5', 'banca' => 'fgv', 'objeto' => 'fgv/e/edital.pdf', 'deposito' => '1', 'texto' => null, 'gz' => AR::compactar('edital repetido')],
    ['id' => '22', 'documento' => '6', 'banca' => 'fgv', 'objeto' => 'fgv/e/prova.pdf', 'deposito' => '1', 'texto' => 'prova antiga em texto puro', 'gz' => null],
    ['id' => '23', 'documento' => '7', 'banca' => 'fgv', 'objeto' => 'fgv/e/outra.pdf', 'deposito' => '2', 'texto' => 'depósito 2 sem cliente', 'gz' => null],
]];
$s3Mem->gravacoes = 0;
$mig = $repoT->migrarTextos('fgv', 60);
igual([$mig['migrados'], $mig['falhas'], $mig['restam'], $s3Mem->gravacoes], [2, 1, false, 2], 'migração: o documento repetido sobe uma vez; depósito ausente é falha');
igual(array_map(fn($e) => $e[1][0], $bancoT->escritas), ['{5,6}'], 'migração: só marca os documentos conferidos (numa consulta)');
confere(!str_contains(implode(' ', array_column($bancoT->escritas, 0)), 'texto = null'), 'migração: não apaga a cópia do banco');
$bancoT->escritas = [];
$s3Mem->corromper = true;
$bancoT->lotes = [[['id' => '30', 'documento' => '9', 'banca' => 'fgv', 'objeto' => 'fgv/e/z.pdf', 'deposito' => '1', 'texto' => 'conteúdo', 'gz' => null]]];
$mig = $repoT->migrarTextos('fgv', 60);
confere($mig['migrados'] === 0 && $mig['falhas'] === 1 && $bancoT->escritas === [], 'migração: conferência diferente não marca o texto');
$s3Mem->corromper = false;
// limpeza das cópias no banco
$loteLimpeza = [
    ['id' => '40', 'documento_id' => '140', 'banca_registro' => 'fgv', 'banca' => 'fgv', 'objeto' => 'fgv/e/edital.pdf', 'deposito' => '1', 'texto' => null, 'gz' => AR::compactar('edital repetido')],
    ['id' => '41', 'documento_id' => '141', 'banca_registro' => 'fgv', 'banca' => 'fgv', 'objeto' => 'fgv/e/prova.pdf', 'deposito' => '1', 'texto' => 'outro conteúdo', 'gz' => null],
    ['id' => '42', 'documento_id' => '142', 'banca_registro' => 'fgv', 'banca' => 'fgv', 'objeto' => 'fgv/e/nada.pdf', 'deposito' => '1', 'texto' => 'sem objeto', 'gz' => null],
    ['id' => '43', 'documento_id' => '143', 'banca_registro' => 'fgv', 'banca' => 'fgv', 'objeto' => 'fgv/e/outra.pdf', 'deposito' => '2', 'texto' => 'depósito 2', 'gz' => null],
];
$bancoT->escritas = [];
$bancoT->lotes = [$loteLimpeza];
$lt = $repoT->limparTextos(60, false);
igual([$lt['conferidos'], $lt['limpos'], $lt['divergentes'], $lt['ausentes'], $lt['sem_deposito'], $lt['restam'], $bancoT->escritas],
    [4, 1, 1, 1, 1, false, []], 'limpeza sem --aplicar: confere e conta, não grava nada');
$bancoT->lotes = [$loteLimpeza];
$lt = $repoT->limparTextos(60);
igual(array_map(fn($e) => [str_contains($e[0], 'texto = null'), str_contains($e[0], 'texto_armazenado = false'), $e[1][0]], $bancoT->escritas),
    [[true, false, '{40}'], [false, true, '{141,142}']],
    'limpeza: zera só a cópia igual ao armazenamento; ausente ou diferente volta a ser lido do banco; depósito sem cliente fica como está');

// ------------------------------------------------------------------ bases de questões por banca
use DizTudo\Domain\RegrasBases as RBa;
$reg = array_map([RBa::class, 'linha'], [
    ['id' => 'cebraspe', 'bancas' => '{cebraspe}', 'papel' => 'principal', 'janela_anos' => '10', 'ano_inicio' => null, 'ano_fim' => null, 'situacao' => 'ativa'],
    ['id' => 'cebraspe_antigas', 'bancas' => '{cebraspe}', 'papel' => 'auxiliar', 'janela_anos' => null, 'ano_inicio' => null, 'ano_fim' => null, 'situacao' => 'ativa'],
    ['id' => 'grupo_a', 'bancas' => '{vunesp,cesgranrio,ibfc,quadrix,consulplan}', 'papel' => 'unica', 'janela_anos' => null, 'ano_inicio' => null, 'ano_fim' => null, 'situacao' => 'ativa'],
    ['id' => 'fgv', 'bancas' => '{fgv}', 'papel' => 'unica', 'janela_anos' => null, 'ano_inicio' => null, 'ano_fim' => null, 'situacao' => 'cheia'],
]);
igual([RBa::escolher($reg, 'cebraspe', 2017, 2026), RBa::escolher($reg, 'cebraspe', 2016, 2026), RBa::escolher($reg, 'cebraspe', null, 2026)],
    ['cebraspe', 'cebraspe_antigas', 'cebraspe'], 'bases: janela de 10 anos (2017 fica, 2016 vai para a auxiliar, sem ano fica)');
igual([RBa::escolher($reg, 'quadrix', 2010, 2026), RBa::escolher($reg, 'fgv', 2024, 2026), RBa::escolher($reg, 'aocp', 2024, 2026)], ['grupo_a', null, null],
    'bases: banca de grupo; base cheia não recebe; banca sem base');
$reg2 = $reg; $reg2[1]['ano_fim'] = 2010; $reg2[] = RBa::linha(['id' => 'cebraspe_antigas_2', 'bancas' => '{cebraspe}', 'papel' => 'auxiliar', 'janela_anos' => null, 'ano_inicio' => '2011', 'ano_fim' => null, 'situacao' => 'ativa']);
igual([RBa::escolher($reg2, 'cebraspe', 2009, 2026), RBa::escolher($reg2, 'cebraspe', 2013, 2026)], ['cebraspe_antigas', 'cebraspe_antigas_2'], 'bases: auxiliares por intervalo de anos');
igual([RBa::lerId('fgv:123'), RBa::lerId('grupo_a:7'), RBa::lerId('123'), RBa::lerId('x:1;drop')], [['fgv', '123'], ['grupo_a', '7'], null, null], 'bases: id de questão "<base>:<id>"');
// ------------------------------------------------------------------ blocos de conhecimento e estrutura do edital
use DizTudo\Domain\RegrasQuestoes as RQb;
use DizTudo\Domain\RegrasEdital as RE;
igual([RQb::blocoDoArquivo('051_AEB_24_CB1_01.pdf', ''), RQb::blocoDoArquivo('038_ANM_CG2_01.pdf', ''), RQb::blocoDoArquivo('951_ANTT_004_01.pdf', ''),
    RQb::blocoDoArquivo('prova.pdf', 'Prova objetiva – Conhecimentos Especializados'), RQb::blocoDoArquivo('MATRIZ_CARGO_1.pdf', 'Caderno')],
    ['basicos', 'basicos', 'especificos', 'especializados', null], 'bloco pelo nome do arquivo (Cebraspe) e pela descrição');
$cadFgv = "INSTRUÇÕES\nA prova tem conhecimentos básicos e específicos.\n\nCONHECIMENTOS BÁSICOS\nLíngua Portuguesa\n1\nQual a função da vírgula?\n(A) a\n(B) b\n(C) c\n2\nOutra questão\n(A) a\n(B) b\n\nConhecimentos Específicos\n3\nSobre atos administrativos\n(A) a\n(B) b\n4\nSobre licitações\n(A) a\n(B) b\n";
$qsF = RQb::separar('fgv', $cadFgv);
igual(RQb::blocos($cadFgv, $qsF), [1 => 'basicos', 2 => 'basicos', 3 => 'especificos', 4 => 'especificos'], 'bloco pelos títulos dentro do caderno (a frase das instruções não conta)');
igual(RQb::blocos("1 Item sem título.\n\n2 Outro item.", RQb::separar('cebraspe', "1 Item sem título.\n\n2 Outro item."), '051_AEB_24_CB2_01.pdf'), [1 => 'basicos', 2 => 'basicos'],
    'sem título no caderno, vale o bloco do arquivo');
// formato e separadores das demais bancas (amostras reais de 07/12/2026, resumidas)
$alt4 = "\n(A) um\n(B) dois\n(C) três\n(D) quatro\n";
$capaNum = "01. Você recebeu do fiscal o material.\n02. Verifique se o material está em ordem.\n03. Marque com caneta azul.\n\n";
$cad = $capaNum;
for ($i = 1; $i <= 12; $i++) $cad .= "QUESTÃO " . sprintf('%02d', $i) . " – Enunciado da questão $i?" . $alt4 . "\n";
$fmt = null;
$qs = RQb::separar('consulplan', $cad, $fmt);
igual([$fmt, count($qs), $qs[0]['n'], $qs[0]['tipo'], $qs[11]['enunciado']], ['multipla', 12, 1, 'multipla_4', 'Enunciado da questão 12?'],
    'múltipla: "QUESTÃO 01 –" em maiúsculas, e as instruções numeradas da capa não ganham das questões');
$ce = "-- CONHECIMENTOS ESPECÍFICOS --\n\nJulgue os itens a seguir.\n\n";
for ($i = 51; $i <= 62; $i++) $ce .= "$i O item número $i afirma algo sobre o tema.\n\n";
$qs = RQb::separar('cebraspe', $ce, $fmt);
igual([$fmt, count($qs), $qs[0]['n'], end($qs)['n'], $qs[0]['tipo']], ['certo_errado', 12, 51, 62, 'certo_errado'], 'certo/errado: numeração que começa em 51 (conhecimentos específicos)');
$ceb = '';
for ($i = 1; $i <= 4; $i++) $ceb .= "Questão $i\n<COD>\n\nAssinale a opção correta sobre o tema $i.\n\nA primeira opção.\n\nB segunda opção.\n\nC terceira opção.\n\nD quarta opção.\n\n";
$qs = RQb::separar('cebraspe', $ceb, $fmt);
igual([$fmt, count($qs), $qs[2]['alternativas'][1] ?? null, $qs[2]['tipo']], ['multipla', 4, 'segunda opção.', 'multipla_4'], 'Cebraspe de múltipla escolha: alternativas "A texto" sem parênteses');
$ibfc = '';
for ($i = 1; $i <= 4; $i++) $ibfc .= "$i) Enunciado $i da prova:\n\na) Estrelas c) Sol\n\nb) Lua d) Terra\n\n";
$qs = RQb::separar('ibfc', $ibfc);
igual([count($qs), $qs[0]['alternativas']], [4, ['Estrelas', 'Lua', 'Sol', 'Terra']], 'alternativas minúsculas em duas colunas voltam à ordem das letras');
$aocp = "Texto 1\n";
for ($i = 1; $i <= 5; $i++) $aocp .= ($i === 3 ? "7\n" : '') . sprintf('%02d', $i) . " " . ($i === 4 ? '“Citação” no enunciado' : "Enunciado $i") . "\n(A) a\n(B) b\n(C) c\n(D) d\n(E) e\n";
$qs = RQb::separar('aocp', $aocp);
igual([count($qs), array_column($qs, 'n'), $qs[0]['tipo']], [5, [1, 2, 3, 4, 5], 'multipla_5'], 'número seguido de espaço ("01 Enunciado"), número de página na linha de cima e enunciado com aspas');
$colado = '';
for ($i = 1; $i <= 3; $i++) $colado .= "QUESTÃO $i – Qual fórmula?\n\nA)P Q\n\nB)Q P\n\nC)P P\n\nD)Q Q\n\nE)P\n\n";
$qs = RQb::separar('fundatec', $colado);
igual([count($qs), count($qs[0]['alternativas'])], [3, 5], 'alternativas coladas no parêntese ("A)P Q")');
$capaCE = "Marque o campo designado com o código C, caso julgue o item CERTO; ou o campo designado com o código E, caso julgue o item ERRADO.\n\n";
$qs = RQb::separar('quadrix', $capaCE . "1 Primeiro item a julgar.\n\n2 Segundo item.\n\n3 Terceiro item.\n", $fmt);
igual([$fmt, count($qs)], ['certo_errado', 3], 'certo/errado pela instrução da capa, em qualquer banca');
$jul = "Julgue os itens abaixo:\nI. um\nII. dois\nEstá correto o que se afirma em:\n";
$cadJ = '';
for ($i = 1; $i <= 4; $i++) $cadJ .= "QUESTÃO $i\n$jul(A) I\n(B) II\n(C) I e II\n(D) nenhum\n(E) todos\n\n";
RQb::separar('ibgp', $cadJ, $fmt);
igual($fmt, 'multipla', '"julgue os itens" em questão de múltipla escolha não vira certo/errado');
$tax = ['por' => ['nome' => 'Língua Portuguesa', 'apelidos' => ['portugues']], 'civ' => ['nome' => 'Direito Civil', 'apelidos' => []],
    'pcv' => ['nome' => 'Direito Processual Civil', 'apelidos' => ['processo civil']], 'inf' => ['nome' => 'Informática', 'apelidos' => ['nocoes de informatica']],
    'leg' => ['nome' => 'Legislação específica do órgão', 'apelidos' => ['legislacao', 'regimento interno']]];
igual([RE::reconhecer('LÍNGUA PORTUGUESA', $tax), RE::reconhecer('Noções de Direito Processual Civil', $tax), RE::reconhecer('Direito Civil', $tax),
    RE::reconhecer('Noções de Informática', $tax), RE::reconhecer('Regimento Interno da Câmara', $tax), RE::reconhecer('Física', $tax)],
    ['por', 'pcv', 'civ', 'inf', 'leg', null], 'edital: reconhece a disciplina pelo nome (o termo mais longo vence)');
$est = RE::estrutura(['cargo' => 'Analista – Área 1', 'disciplinas' => [
    ['nome' => 'Língua Portuguesa', 'bloco' => 'basicos', 'nomeBloco' => 'Conhecimentos Gerais', 'questoes' => 20, 'topicos' => ['Crase', ' ', 'Regência']],
    ['nome' => 'Direito Civil', 'nomeBloco' => 'Conhecimentos Específicos', 'questoes' => '30', 'topicos' => []],
    ['nome' => 'Física', 'bloco' => 'invalido', 'questoes' => 999],
]], $tax);
igual([count($est['blocos']), $est['blocos'][0]['bloco'], $est['blocos'][0]['questoes'], $est['blocos'][0]['conteudos'][0]['topicos'], $est['blocos'][1]['bloco'],
    $est['blocos'][1]['conteudos'][0]['disciplina'], $est['blocos'][2]['bloco'], $est['blocos'][2]['conteudos'][0]['questoes']],
    [3, 'basicos', 20, ['Crase', 'Regência'], 'especificos', 'civ', null, null], 'edital: estrutura por bloco, bloco pelo nome do edital, limites conferidos');
igual(RE::paraInterface($est['cargo'], $est['blocos'])['disciplinas'][1], ['nome' => 'Direito Civil', 'disciplina' => 'civ', 'bloco' => 'especificos',
    'nomeBloco' => 'Conhecimentos Específicos', 'questoes' => 30, 'topicos' => []], 'edital: estrutura gravada volta no formato da extração');
lanca(fn() => RE::estrutura(['cargo' => '', 'disciplinas' => [['nome' => 'x']]], $tax), \DizTudo\Domain\ErroValidacao::class, 'edital: cargo obrigatório');
igual(RE::chaveCargo('Analista Judiciário – Área Judiciária'), RE::chaveCargo('analista judiciario area judiciaria'), 'edital: chave do cargo sem acentos e pontuação');
RQb::usarTaxonomia(fn() => [['xyz' => 'Disciplina do banco'], []]);
igual(RQb::disciplinas(), ['xyz' => 'Disciplina do banco'], 'taxonomia do banco no lugar das constantes');
RQb::usarTaxonomia(fn() => throw new \RuntimeException('sem tabela'));
igual(isset(RQb::disciplinas()['por']), true, 'sem as tabelas, valem as constantes');
RQb::usarTaxonomia(null);

// órgão e cargos do concurso pelo nome de cada fonte; cargo do caderno
use DizTudo\Domain\RegrasOrgaos as ROrg;
$o = fn($b, $n, $ab = null, $cj = null) => array_values(ROrg::doConcurso($b, $n, $ab, $cj));
igual($o('fcc', 'FCC - 2014 - TRF - 3ª REGIÃO - Analista Judiciário - Contadoria'), ['TRF 3ª REGIÃO', null, null, ['Analista Judiciário - Contadoria']], 'órgão: Estude Grátis com região');
igual($o('fcc', 'FCC - 2015 - TRT - 3ª Região (MG) - Analista Judiciário - Medicina (Psiquiatria)'), ['TRT 3ª Região', null, 'MG', ['Analista Judiciário - Medicina (Psiquiatria)']], 'órgão: região com UF entre parênteses');
igual($o('vunesp', 'VUNESP - 2015 - Prefeitura de São José dos Campos - SP - Analista em Gestão Municipal'), ['Prefeitura de São José dos Campos', null, 'SP', ['Analista em Gestão Municipal']], 'órgão: UF depois do órgão');
igual($o('consulplan', 'Arquivista - Câmara de Belo Horizonte - MG - 2018'), ['Câmara de Belo Horizonte', null, 'MG', ['Arquivista']], 'órgão: cargo antes, ano no fim');
igual($o('fcc', 'Analista Ministerial - Área Jurídica - MPE-PE - 2018'), ['MPE-PE', null, null, ['Analista Ministerial - Área Jurídica']], 'órgão: cargo com área');
igual($o('fgv', 'Concurso Público para a Secretaria de Estado da Assistência Social do Sergipe - SEASIC'), ['Secretaria de Estado da Assistência Social do Sergipe', 'SEASIC', null, []], 'órgão: FGV com sigla');
igual($o('fgv', 'Concurso Público para a Prefeitura de Belo Horizonte - Diversos Cargos'), ['Prefeitura de Belo Horizonte', null, null, []], 'órgão: FGV sem sigla');
igual($o('quadrix', 'Conselho Federal de Odontologia (CFO)'), ['Conselho Federal de Odontologia', 'CFO', null, []], 'órgão: Quadrix com sigla entre parênteses');
igual($o('cebraspe', 'Câmara Municipal de Boa Vista/RR', 'CMBV 25', '[{"area": "ADVOGADO DA UNIÃO", "idArea": "01"}]'), ['Câmara Municipal de Boa Vista', 'CMBV', 'RR', ['Advogado da União']], 'órgão: Cebraspe com cargos da lista');
igual($o('cebraspe', null, 'AGU - ADVOGADO 2022'), ['AGU', 'AGU', null, []], 'órgão: Cebraspe sem nome usa a sigla');
igual($o('ibfc', 'IBFC 497'), [null, null, null, []], 'órgão: formato desconhecido fica sem órgão');
igual(ROrg::cargoDoCaderno([1 => 'Analista', 2 => 'Pesquisador'], 'PROVA OBJETIVA – OPÇÃO 40001834: PESQUISADOR', '117_EMBRAPA_PESQUISADOR_034_01.pdf'), 2, 'cargo do caderno pela descrição');
igual(ROrg::cargoDoCaderno([1 => 'Analista Judiciário', 2 => 'Técnico Judiciário'], 'PROVA OBJETIVA', '084_PC_CE_001_01.pdf'), null, 'cargo do caderno: sem certeza, null');
igual(ROrg::cargoDoCaderno([7 => 'Arquivista'], 'Prova', 'x.pdf'), 7, 'cargo do caderno: concurso de um cargo só');

// pdftotext: páginas pela quebra \f (poppler põe depois de cada página, Xpdf não põe depois da última) e instalador
use DizTudo\Infra\Pdf\ExtratorPdf as EPdf;
use DizTudo\Infra\Pdf\InstaladorPdftotext as IPdf;
igual([EPdf::paginas("a\fb\fc\f"), EPdf::paginas("a\fb\fc"), EPdf::paginas(''), EPdf::paginas("a\f \n")], [3, 3, 1, 1], 'páginas do pdftotext (poppler e Xpdf)');
$dirX = sys_get_temp_dir() . '/dz_xpdf_' . getmypid();
$instX = new IPdf("$dirX/bin/pdftotext", fn(string $u) => 'pacote adulterado');
$r1 = $instX->garantir();
$r2 = $instX->garantir();
igual([$r1['situacao'], str_contains($r1['detalhe'] ?? '', 'SHA-256'), $r2['situacao'], is_file("$dirX/bin/pdftotext")], ['falhou', true, 'aguardando', false],
    'instalador: pacote com soma diferente não instala e espera um dia');
@unlink("$dirX/bin/pdftotext.falhou"); @rmdir("$dirX/bin"); @rmdir($dirX);

// editais em massa: trecho, leitura de todos os cargos e assunto de cada tópico
use DizTudo\Domain\RegrasEdital as REd;
use DizTudo\Domain\RegrasQuestoes as RQed;
$longo = str_repeat('x', 50000) . ' ANEXO II – CONTEÚDO PROGRAMÁTICO ' . str_repeat('y', 60000);
igual([mb_strlen(REd::trecho('curto')), str_contains(REd::trecho($longo), 'CONTEÚDO PROGRAMÁTICO'), str_starts_with(REd::trecho($longo), 'xxxx')], [5, true, true], 'trecho do edital longo leva o conteúdo programático');
$discTx = array_map(fn($n) => ['nome' => $n, 'apelidos' => []], RQed::disciplinas());
$lidoEd = REd::lerTodos(['dataProva' => '2025-13-99', 'comuns' => [['nome' => 'Língua Portuguesa', 'topicos' => ['Crase']]],
    'cargos' => [['cargo' => 'Analista', 'disciplinas' => [['nome' => 'Direito Administrativo']]], ['cargo' => 'ANALISTA'], ['cargo' => ''], 'x']], $discTx);
igual([$lidoEd['data_prova'], count($lidoEd['cargos']), count($lidoEd['cargos'][0]['blocos'][0]['conteudos'] ?? [])], [null, 1, 2], 'lerTodos: comuns no cargo, repetidos e vazios fora, data inválida ignorada');
igual(REd::lerTodos(['cargos' => []], $discTx)['cargos'], [], 'lerTodos: edital sem estrutura');
igual([REd::assuntoDoTopico('Emprego do sinal indicativo de crase.', RQed::assuntos()['por']), REd::assuntoDoTopico('Lei nº 8.112/1990 e alterações.', RQed::assuntos()['adm']),
    REd::assuntoDoTopico('Organização da administração pública: centralização.', RQed::assuntos()['adm']), REd::assuntoDoTopico('Noções de arquivologia.', RQed::assuntos()['por'])],
    ['p09', 'a05', 'a02', null], 'assunto do tópico do edital');

// PD0022: a seleção para o pedido é mais estreita que a validação histórica.
RQed::usarTaxonomia([['mat'=>'Matemática','rlm'=>'Lógica'], ['mat'=>['m1'=>'Números','m2'=>'Inteiros'],'rlm'=>['r1'=>'Lógica']],
    ['mat'=>['m1'=>['elegivel'=>false],'m2'=>['elegivel'=>true]]], ['rlm'=>['antigo'=>['mat','m2']]]]);
$pedido = RQed::prompt('fcc', [], ['mat']);
igual([str_contains($pedido,'m2=Inteiros'),str_contains($pedido,'m1=Números'),str_contains($pedido,'r1=Lógica')], [true,false,false], 'pedido limitado às folhas das disciplinas prováveis');
igual(RQed::lerClassificacao([['n'=>1,'d'=>'rlm','a'=>'antigo'],['n'=>2,'d'=>'mat','a'=>'m1']], [1,2]),
    [1=>['disciplina'=>'mat','assunto'=>'m2'],2=>['disciplina'=>'mat','assunto'=>'m1']], 'alias traduzido e pai histórico aceito');
igual(REd::reconhecer('Matemática', ['rlm'=>['nome'=>'Lógica','apelidos'=>['matematica']], 'mat'=>['nome'=>'Matemática','apelidos'=>[]]]),
    'mat','nome oficial prevalece sobre apelido antigo');
RQed::usarTaxonomia(null);

$textoLongo = 'Abertura' . str_repeat('á', 800) . 'Assinale a alternativa correta.';
$pedidoLongo = RQed::prompt('fgv', [['n'=>1,'contexto'=>'Comando do bloco','texto'=>$textoLongo]]);
preg_match('/^1\) (.*)$/m', $pedidoLongo, $trecho);
igual([mb_strlen($trecho[1] ?? ''), str_contains($pedidoLongo,'Comando do bloco'),
    str_starts_with($trecho[1] ?? '','Abertura'),str_ends_with($trecho[1] ?? '','Assinale a alternativa correta.')],
    [700,true,true,true], 'pedido para enunciado longo preserva contexto, início e comando final');

// classificação local (sem IA): termos, títulos de seção e folha mais provável
use DizTudo\Domain\RegrasClassificacaoLocal as CL;
igual(CL::termos('A Lei nº 8.112/1990 e os servidores públicos'), ['8112', '1990', 'servid', 'public'], 'classificação local: termos com número de lei e radicais');
$recT = CL::reconhecedor(['por' => ['nome' => 'Língua Portuguesa', 'apelidos' => ['portugues']], 'leg' => ['nome' => 'Legislação específica do órgão', 'apelidos' => ['legislacao']],
    'rad' => ['nome' => 'Radiologia e Ciências Radiológicas', 'apelidos' => []], 'pen' => ['nome' => 'Direito Penal', 'apelidos' => []]], []);
igual([CL::disciplinaDoTitulo('Língua Portuguesa', $recT), CL::disciplinaDoTitulo('Legislação EBSERH', $recT), CL::disciplinaDoTitulo('radiologia e diagnostico por imagem', $recT)],
    ['por', 'leg', 'rad'], 'classificação local: títulos de seção');
$cadT = "CONHECIMENTOS BÁSICOS\n\nLíngua Portuguesa\n\n1\n\nAssinale a frase com crase correta.\n\n2\n\nIndique a voz passiva.\n\nCONHECIMENTOS ESPECÍFICOS\n\n3\n\nSobre a dose de radiação ionizante.\n";
igual(CL::secoes($cadT, [['n' => 1, 'texto' => 'Assinale a frase com crase correta.'], ['n' => 2, 'texto' => 'Indique a voz passiva.'], ['n' => 3, 'texto' => 'Sobre a dose de radiação ionizante.']], $recT, 'tecnico-em-radiologia.pdf'),
    [1 => 'por', 2 => 'por', 3 => 'rad'], 'classificação local: seções do caderno (específicos = disciplina do cargo)');
$idxT = CL::indice([['disciplina' => 'por', 'codigo' => 'p09', 'nome' => 'Crase', 'pai' => null, 'elegivel' => false], ['disciplina' => 'por', 'codigo' => 'p09s01', 'nome' => 'Ocorrência da crase', 'pai' => 'p09', 'elegivel' => true],
    ['disciplina' => 'por', 'codigo' => 'p12s03', 'nome' => 'Voz ativa e passiva', 'pai' => null, 'elegivel' => true], ['disciplina' => 'rad', 'codigo' => 'r1', 'nome' => 'Efeitos biológicos da radiação ionizante', 'pai' => null, 'elegivel' => true]]);
$rT = CL::classificarCaderno([['n' => 1, 'texto' => 'Assinale a frase com crase correta.'], ['n' => 2, 'texto' => 'Indique a voz passiva.']], $idxT, [], [], [1 => 'por', 2 => 'por']);
igual([$rT[1]['assunto'], $rT[2]['assunto']], ['p09s01', 'p12s03'], 'classificação local: folha mais provável dentro da disciplina da seção');

// Anthropic: erros com tipo e mensagem; créditos esgotados param a rodada
$eA = \DizTudo\Infra\Anthropic\ClienteAnthropic::erro(400, ['error' => ['type' => 'invalid_request_error', 'message' => 'Your credit balance is too low to access the Anthropic API.']]);
confere($eA->sobrecarga && $eA->diaria && str_contains($eA->getMessage(), 'créditos da API acabaram'), 'Anthropic: créditos esgotados param a rodada', $eA->getMessage());
$eA = \DizTudo\Infra\Anthropic\ClienteAnthropic::erro(429, ['error' => ['type' => 'rate_limit_error', 'message' => 'Number of requests has exceeded your rate limit']], 12);
confere($eA->sobrecarga && !$eA->diaria && $eA->esperarSegundos === 12 && str_contains($eA->getMessage(), 'rate_limit_error'), 'Anthropic: limite de pedidos com espera', $eA->getMessage());
$eA = \DizTudo\Infra\Anthropic\ClienteAnthropic::erro(400, ['error' => ['type' => 'invalid_request_error', 'message' => 'model: not found']]);
confere(!$eA->sobrecarga && str_contains($eA->getMessage(), 'model: not found'), 'Anthropic: erro comum não é sobrecarga', $eA->getMessage());
// modelo da classificação: bloco próprio ou o modelo geral
[$mC, $rC] = \DizTudo\App::modeloClassificacao(new \DizTudo\Application\Config(['ia' => ['provedor' => 'gemini', 'chave' => 'g', 'classificacao' => ['provedor' => 'anthropic', 'modelo' => 'claude-haiku-5-5', 'chave' => 'a']]]));
igual([get_class($mC), $rC], [\DizTudo\Infra\Anthropic\ClienteAnthropic::class, 'anthropic:claude-haiku-5-5'], 'classificação com bloco próprio usa o Haiku');
[$mC, $rC] = \DizTudo\App::modeloClassificacao(new \DizTudo\Application\Config(['ia' => ['provedor' => 'gemini', 'chave' => 'g', 'modelo' => 'gemini-3.5-flash']]));
igual([get_class($mC), $rC], [\DizTudo\Infra\Gemini\ClienteGemini::class, 'gemini:gemini-3.5-flash'], 'sem bloco, a classificação usa o modelo geral');
[$mC, $rC] = \DizTudo\App::modeloClassificacao(new \DizTudo\Application\Config(['ia' => ['classificacao' => ['provedor' => 'anthropic', 'modelo' => 'claude-haiku-5-5', 'chave' => 'a']]]), 'claude-sonnet-5-5', 16000, 600);
igual([get_class($mC), $rC], [\DizTudo\Infra\Anthropic\ClienteAnthropic::class, 'anthropic:claude-sonnet-5-5'], 'avaliar-ia --modelo troca o modelo com a mesma chave');
[$mC, $rC] = \DizTudo\App::modeloClassificacao(new \DizTudo\Application\Config(['ia' => ['provedor' => 'gemini', 'chave' => 'g', 'modelo' => 'gemini-3.5-flash']]), 'claude-opus-5-5');
igual($rC, 'gemini:gemini-3.5-flash', 'sem bloco próprio, --modelo não cria cliente da Anthropic');

// Cebraspe antiga, sem linha em branco: o comando do grupo seguinte (e o caso clínico) vêm colados no item
$cola = "Considerando o quadro, julgue os itens a seguir.\n\n1 O primeiro item afirma algo correto sobre o tema.\n\n"
    . "2 O segundo item termina aqui (NMDA).\nAcerca das alterações do equilíbrio ácido-básico, julgue os itens que se seguem.\n\n"
    . "3 O terceiro item fala de acidose.\nUm indivíduo de cinquenta anos de idade, previamente hígido, foi atendido na emergência com dor abdominal na fossa ilíaca esquerda havia quarenta e oito horas, sem febre.\nConsiderando esse quadro clínico, julgue os itens que se seguem.\n\n"
    . "4 Recomenda-se dieta líquida.\n\n5 Sem colagem aqui. Outra frase do mesmo item.\n\n";
$sepC = \DizTudo\Domain\RegrasQuestoes::separarCertoErrado($cola);
igual(array_map(fn($q) => [$q['texto'], mb_substr($q['contexto'], 0, 14)], $sepC), [
    ['O primeiro item afirma algo correto sobre o tema.', 'Considerando o'],
    ['O segundo item termina aqui (NMDA).', 'Considerando o'],
    ['O terceiro item fala de acidose.', 'Acerca das alt'],
    ['Recomenda-se dieta líquida.', 'Um indivíduo d'],
    ['Sem colagem aqui. Outra frase do mesmo item.', 'Um indivíduo d'],
], 'Cebraspe: comando e caso colados no item vão para os itens seguintes');

echo $falhas ? "\n$falhas de $total testes falharam\n" : "$total testes passaram\n";
exit($falhas ? 1 : 0);
