<?php
declare(strict_types=1);

namespace DizTudo\Application;

use DizTudo\Domain\RegrasQuestoes;
use DizTudo\Infra\Db\BasesQuestoes;
use DizTudo\Infra\Db\ErroBanco;
use DizTudo\Infra\Ia\ErroIa;
use DizTudo\Infra\Ia\Modelo;
use DizTudo\Repository\AcervoRepository;
use DizTudo\Repository\ItensRepository;
use DizTudo\Repository\QuestoesRepository;

/**
 * Separa os cadernos de prova em questões e classifica cada questão por disciplina e assunto com a IA, aos poucos
 * (roda nas tarefas agendadas do acervo, quando a fila de PDFs da banca já acabou). Respeita um limite diário de
 * pedidos, porque a cota gratuita da IA é dividida com os usuários.
 */
final class ClassificacaoService
{
    /** @var array<string, array<string, list<array>>> seções de gabarito já lidas, por banca:evento (só nesta rodada) */
    private array $gabaritosLidos = [];

    public function __construct(
        private readonly QuestoesRepository $questoes,
        private readonly AcervoRepository $acervo,
        private readonly ?Modelo $ia,
        private readonly int $limiteDiario = 400,
        private readonly ?ItensRepository $itens = null,
        private readonly ?BasesQuestoes $bases = null,
        private readonly ?string $modeloIa = null,   // provedor:modelo, gravado em cadernos.modelo_ia
        private readonly ?\Closure $dormir = null,   // espera entre tentativas (nos testes, sem esperar de verdade)
        private readonly ?\DizTudo\Repository\ExpurgoQuestoesRepository $expurgo = null,
    ) {
    }

    /** @return array{cadernos:int, questoes:int, pedidos:int, motivo:string} */
    public function processar(callable $log, int $limiteSegundos = 400, int $maxCadernos = 8, ?string $arquivoId = null): array
    {
        $r = ['cadernos' => 0, 'questoes' => 0, 'pedidos' => 0, 'motivo' => 'fila vazia'];
        if (!$this->ia) { $r['motivo'] = 'IA desligada'; return $r; }
        $inicio = time();
        foreach ($this->questoes->cadernos($maxCadernos, $arquivoId) as $c) {
            if (time() - $inicio > $limiteSegundos) { $r['motivo'] = 'tempo'; break; }
            $id = (string)$c['id'];
            // base da banca para o ano do concurso (Cebraspe: últimos 10 anos ou antigas)
            $destino = $this->bases?->paraGravar((string)$c['banca'], $c['ano'] !== null ? (int)$c['ano'] : null);
            if ($destino === null) { $log("questões: caderno $id sem base configurada ({$c['banca']}, {$c['ano']})"); continue; }
            [$baseId, $base] = $destino;
            $c['modelo_ia'] = $this->modeloIa;
            $prep = $this->preparar($c, $base, $log);
            if ($prep === null) continue;
            ['c' => $c, 'lista' => $lista, 'faltam' => $faltam] = $prep;
            try {
                $provaveis = $this->questoes->disciplinasProvaveis((int)$c['concurso_id'], $c['cargo_id']);
                foreach (array_chunk($faltam, RegrasQuestoes::POR_PEDIDO) as $grupo) {
                    if ($this->questoes->pedidosHoje() >= $this->limiteDiario) { $r['motivo'] = 'limite diário'; return $this->fechar($r); }
                    $qs = array_map(fn($k) => $lista[$k], $grupo);
                    $cls = $this->classificarGrupo((string)$c['banca'], $qs, $provaveis, $r, $log, $inicio, $limiteSegundos);
                    if ($cls === null) { $r['motivo'] = 'limite diário'; return $this->fechar($r); }
                    foreach ($grupo as $k) if (isset($cls[$lista[$k]['n']])) $lista[$k] = $cls[$lista[$k]['n']] + ['fonte' => $this->modeloIa ?? 'ia'] + $lista[$k];
                }
            } catch (ErroBanco $e) {
                // problema de banco (base fora do ar, estrutura em troca): passageiro, não conta tentativa do caderno
                $r['motivo'] = 'banco indisponível';
                $log("questões: caderno $id: " . $e->getMessage());
                return $this->fechar($r);
            } catch (ErroIa $e) {
                if ($e->sobrecarga) { $r['motivo'] = 'cota da IA no momento'; $log('questões: ' . $e->getMessage()); return $this->fechar($r); }
                $this->questoes->falhou($id);
                $log("questões: caderno $id: " . $e->getMessage());
                continue;
            } catch (\Throwable $e) {
                $this->questoes->falhou($id);
                $log("questões: caderno $id: " . $e->getMessage());
                continue;
            }
            $carregado = ($c['situacao'] ?? null) === 'carregado';
            try {
                $linhas = array_map(fn($q) => ['n' => $q['n'], 'hash' => $q['hash'], 'disciplina' => $q['disciplina'], 'assunto' => $q['assunto'],
                    'fonte' => $q['fonte'] ?? null, 'bloco' => $q['bloco'] ?? null, 'tipo' => $q['tipo'] ?? null], $lista);
                if ($carregado) {
                    // já na base com texto e gabarito (carga sem IA): só preenche a classificação e agrupa as famílias
                    $this->questoes->atualizarClassificacao($c, $linhas, $baseId, $base);
                    $this->itens?->agruparFamilias($c, $base);
                } else {
                    $this->questoes->gravar($c, $linhas, $baseId, $base);
                }
            } catch (ErroBanco $e) {
                $r['motivo'] = 'banco indisponível';
                $log("questões: caderno $id não gravado: " . $e->getMessage());
                return $this->fechar($r);
            }
            $r['cadernos']++;
            $r['questoes'] += count($lista);
            // caderno de questões: guarda o texto de todas as questões com disciplina reconhecida (antes, só as das disciplinas com
            // lista de assuntos), com o gabarito se já houver
            if ($this->itens && !$carregado) {
                $doPiloto = array_values(array_filter($lista, fn($q) => isset(RegrasQuestoes::disciplinas()[$q['disciplina'] ?? ''])));
                if ($doPiloto) {
                    $resp = $this->gabarito($c, array_column($lista, 'n'));
                    foreach ($doPiloto as $k => $q) $doPiloto[$k] += $resp[$q['n']] ?? ['gabarito' => null, 'gabarito_fonte' => null, 'gabarito_preliminar' => null];
                    $r['itens'] = ($r['itens'] ?? 0) + $this->itens->gravar($c, $doPiloto, $base);
                }
            }
        }
        return $this->fechar($r);
    }

    /**
     * Separa o caderno em questões e junta o que já se sabe delas: bloco, cargo, hash, classificações do mesmo concurso já
     * gravadas na base e classificações prontas (migração 040). Null se o caderno não tiver questões reconhecíveis (marcado
     * como sem_questoes). "faltam" são as posições das questões ainda sem disciplina.
     * @return array{c:array, lista:list<array>, faltam:list<int>}|null
     */
    /** Questões seguradas na quarentena vão para o expurgo, com o texto e as alternativas como saíram da separação. */
    private function registrarSeguradas(array $c, array $lista, array $motivos): void
    {
        if ($this->expurgo === null) return;
        $linhas = [];
        foreach ($lista as $q) {
            $motivo = $motivos[(int)$q['n']] ?? null;
            if ($motivo === null) continue;
            $linhas[] = ['etapa' => 'quarentena', 'motivo' => $motivo, 'banca' => (string)$c['banca'], 'evento' => $c['evento'] ?? null,
                'concurso_id' => $c['concurso_id'] ?? null, 'arquivo_id' => $c['id'], 'numero' => (int)$q['n'],
                'hash' => RegrasQuestoes::hash((string)$q['texto']),
                'detalhe' => ['tipo' => $q['tipo'] ?? null, 'enunciado' => mb_substr((string)($q['enunciado'] ?? $q['texto']), 0, 2000),
                    'alternativas' => $q['alternativas'] ?? [], 'contexto' => mb_substr((string)($q['contexto'] ?? ''), 0, 500)]];
        }
        try { $this->expurgo->registrar($linhas); } catch (\Throwable) { /* o expurgo não pode parar a carga */ }
    }

    private function preparar(array $c, \DizTudo\Infra\Db\Database $base, callable $log): ?array
    {
        $id = (string)$c['id'];
        $texto = $this->acervo->texto($id);
        $formato = null;
        $lista = $texto === null ? [] : RegrasQuestoes::separar((string)$c['banca'], $texto, $formato);
        $c['formato'] = $formato;
        // quarentena por questão: as defeituosas (alternativas faltando, tipo minoritário, antes de um buraco) ficam de fora
        $seguradas = \DizTudo\Domain\RegrasIntegridade::motivosDefeito($lista);
        if ($seguradas) {
            $this->registrarSeguradas($c, $lista, $seguradas);
            $lista = array_values(array_filter($lista, fn($q) => !isset($seguradas[(int)$q['n']])));
        }
        if (count($lista) < RegrasQuestoes::MIN_QUESTOES) {
            $this->questoes->marcar($id, 'sem_questoes');
            $log("questões: caderno $id sem questões reconhecíveis (" . count($lista) . ')');
            return null;
        }
        // bloco de conhecimento de cada questão (títulos do caderno ou nome do arquivo)
        $blocos = RegrasQuestoes::blocos((string)$texto, $lista, (string)($c['nome_arquivo'] ?? ''), (string)($c['descricao'] ?? ''));
        foreach ($lista as $k => $q) $lista[$k]['bloco'] = $blocos[$q['n']] ?? null;
        $conhecidas = $this->questoes->conhecidas($base, (int)$c['concurso_id']);
        // cargo do caderno entre os cargos do evento (catálogo e editais); sem certeza, fica vazio
        $c['cargo_id'] = \DizTudo\Domain\RegrasOrgaos::cargoDoCaderno($this->questoes->cargosDoEvento((int)$c['evento_id']),
            (string)($c['descricao'] ?? ''), (string)($c['nome_arquivo'] ?? ''));
        $faltam = [];
        foreach ($lista as $k => $q) {
            $lista[$k]['hash'] = RegrasQuestoes::hash($q['texto']);
            $lista[$k] += isset($conhecidas[$lista[$k]['hash']]) ? $conhecidas[$lista[$k]['hash']] + ['fonte' => 'mesmo_concurso'] : ['disciplina' => null, 'assunto' => null];
            if ($lista[$k]['disciplina'] === null) $faltam[] = $k;
        }
        // classificações prontas (feitas fora da IA da API, migração 040): essas questões não vão para a IA
        $fontesProntas = [];
        if ($faltam) {
            $prontas = $this->questoes->prontas(array_map(fn($k) => $lista[$k]['hash'], $faltam));
            foreach ($faltam as $i => $k) {
                $p = $prontas[$lista[$k]['hash']] ?? null;
                if (!$p || !isset(RegrasQuestoes::disciplinas()[$p['disciplina']])) continue;
                $lista[$k]['disciplina'] = $p['disciplina'];
                $lista[$k]['assunto'] = $p['assunto'] !== null && isset(RegrasQuestoes::assuntos()[$p['disciplina']][$p['assunto']]) ? $p['assunto'] : null;
                $lista[$k]['fonte'] = $p['fonte'];
                $fontesProntas[$p['fonte']] = true;
                unset($faltam[$i]);
            }
            $faltam = array_values($faltam);
            if (!$faltam && count($fontesProntas) === 1) $c['modelo_ia'] = (string)array_key_first($fontesProntas);
        }
        return ['c' => $c, 'lista' => $lista, 'faltam' => $faltam];
    }

    /**
     * Carga sem IA (decisão de 08/12/2026): grava nas bases os cadernos já separados, com o texto e o gabarito de todas as
     * questões. As que já têm classificação (prontas ou do mesmo concurso) entram classificadas; as outras ficam sem
     * disciplina e sem família (fora do estudo) até a classificação, que só preenche as duas colunas. Caderno com todas as
     * questões classificadas já sai "classificado"; os demais, "carregado".
     * @return array{cadernos:int, questoes:int, classificadas:int, completos:int, motivo:string}
     */
    public function carregar(callable $log, int $limiteSegundos = 480, int $maxCadernos = 400, ?array $bancas = null): array
    {
        $r = ['cadernos' => 0, 'questoes' => 0, 'classificadas' => 0, 'completos' => 0, 'motivo' => 'fila vazia'];
        $inicio = time();
        foreach ($this->questoes->paraCarregar($maxCadernos, $bancas) as $c) {
            if (time() - $inicio > $limiteSegundos) { $r['motivo'] = 'tempo'; break; }
            $id = (string)$c['id'];
            $destino = $this->bases?->paraGravar((string)$c['banca'], $c['ano'] !== null ? (int)$c['ano'] : null);
            if ($destino === null) { $log("carga: caderno $id sem base configurada ({$c['banca']}, {$c['ano']})"); continue; }
            [$baseId, $base] = $destino;
            $c['modelo_ia'] = null;
            try {
                $prep = $this->preparar($c, $base, $log);
                if ($prep === null) continue;
                ['c' => $c, 'lista' => $lista, 'faltam' => $faltam] = $prep;
                $situacao = $faltam ? 'carregado' : 'classificado';
                $this->questoes->gravar($c, array_map(fn($q) => ['n' => $q['n'], 'hash' => $q['hash'], 'disciplina' => $q['disciplina'], 'assunto' => $q['assunto'],
                    'fonte' => $q['fonte'] ?? null, 'bloco' => $q['bloco'] ?? null, 'tipo' => $q['tipo'] ?? null], $lista), $baseId, $base, $situacao,
                    count($faltam) < count($lista));
                if ($this->itens) {
                    $resp = $this->gabarito($c, array_column($lista, 'n'));
                    foreach ($lista as $k => $q) $lista[$k] += $resp[$q['n']] ?? ['gabarito' => null, 'gabarito_fonte' => null, 'gabarito_preliminar' => null];
                    $this->itens->gravar($c, $lista, $base);
                }
            } catch (ErroBanco $e) {
                // base ou central fora do ar: passageiro, não conta tentativa do caderno
                $r['motivo'] = 'banco indisponível';
                $log("carga: caderno $id: " . $e->getMessage());
                break;
            } catch (\Throwable $e) {
                $this->questoes->falhou($id);
                $log("carga: caderno $id: " . $e->getMessage());
                continue;
            }
            $r['cadernos']++;
            $r['questoes'] += count($lista);
            $r['classificadas'] += count($lista) - count($faltam);
            if (!$faltam) $r['completos']++;
        }
        if ($r['classificadas'] > 0) {
            try { $this->questoes->atualizarResumos(); } catch (\Throwable) { /* a próxima rodada atualiza */ }
        }
        return $r;
    }

    /**
     * Aplica, sem IA, as classificações prontas novas aos cadernos já carregados: preenche disciplina e assunto pelo hash,
     * agrupa as famílias das que ganharam disciplina e marca o caderno como classificado quando não falta nenhuma.
     * @return array{cadernos:int, completos:int, motivo:string}
     */
    public function aplicarProntas(callable $log, int $limiteSegundos = 120, int $maxCadernos = 200, ?array $bancas = null): array
    {
        $r = ['cadernos' => 0, 'completos' => 0, 'motivo' => 'fila vazia'];
        $inicio = time();
        foreach ($this->questoes->carregadosComProntas($maxCadernos, $bancas) as $c) {
            if (time() - $inicio > $limiteSegundos) { $r['motivo'] = 'tempo'; break; }
            $id = (string)$c['id'];
            $destino = $this->bases?->paraGravar((string)$c['banca'], $c['ano'] !== null ? (int)$c['ano'] : null);
            if ($destino === null) continue;
            [$baseId, $base] = $destino;
            $c['modelo_ia'] = null;
            try {
                $prep = $this->preparar($c, $base, $log);
                if ($prep === null) continue;
                ['c' => $c, 'lista' => $lista, 'faltam' => $faltam] = $prep;
                $this->questoes->atualizarClassificacao($c, array_map(fn($q) => ['n' => $q['n'], 'hash' => $q['hash'], 'disciplina' => $q['disciplina'],
                    'assunto' => $q['assunto'], 'fonte' => $q['fonte'] ?? null], $lista), $baseId, $base, $faltam ? 'carregado' : 'classificado');
                $this->itens?->agruparFamilias($c, $base);
            } catch (ErroBanco $e) {
                $r['motivo'] = 'banco indisponível';
                $log("prontas: caderno $id: " . $e->getMessage());
                break;
            } catch (\Throwable $e) {
                $log("prontas: caderno $id: " . $e->getMessage());
                continue;
            }
            $r['cadernos']++;
            if (!$faltam) $r['completos']++;
        }
        if ($r['cadernos'] > 0) {
            try { $this->questoes->atualizarResumos(); } catch (\Throwable) { /* a próxima rodada atualiza */ }
        }
        return $r;
    }

    /**
     * Classifica um grupo de questões: um pedido com as disciplinas (e os assuntos das prováveis) e, para as que vierem
     * sem assunto de uma disciplina fora das prováveis, um pedido de detalhe por disciplina. Null se bater o limite diário.
     * @return array<int, array{disciplina:string, assunto:?string}>|null
     */
    private function classificarGrupo(string $banca, array $qs, array $provaveis, array &$r, callable $log, int $inicio, int $limiteSegundos): ?array
    {
        $cls = RegrasQuestoes::lerClassificacao(RegrasQuestoes::json($this->enviar(RegrasQuestoes::prompt($banca, $qs, $provaveis), $r, $log, $inicio, $limiteSegundos)['texto']), array_column($qs, 'n'));
        if (count($cls) < count($qs) * 0.6) throw new \RuntimeException('a IA classificou só ' . count($cls) . ' de ' . count($qs));
        // Se o edital faltar ou o caderno cobrir outras disciplinas, detalha em uma segunda fase.
        $detalhar = [];
        foreach ($qs as $q) {
            $item = $cls[$q['n']] ?? null;
            if ($item && $item['assunto'] === null && !empty(RegrasQuestoes::assuntos()[$item['disciplina']])
                && !in_array($item['disciplina'], $provaveis, true)) {
                $detalhar[$item['disciplina']][] = $q;
            }
        }
        foreach ($detalhar as $disciplina => $itens) {
            if ($this->questoes->pedidosHoje() >= $this->limiteDiario) return null;
            $folhas = RegrasQuestoes::lerClassificacao(RegrasQuestoes::json($this->enviar(RegrasQuestoes::prompt($banca, $itens, [$disciplina]), $r, $log, $inicio, $limiteSegundos)['texto']), array_column($itens, 'n'));
            foreach ($folhas as $numero => $folha) {
                if ($folha['assunto'] !== null && $folha['disciplina'] === $disciplina) $cls[$numero] = $folha;
            }
        }
        return $cls;
    }

    /**
     * Avalia a IA da classificação contra as classificações prontas de um caderno (gabarito feito pelo Claude), sem gravar
     * nada além da contagem de pedidos e tokens. @return array{questoes:int, disciplina:int, assunto:int, pedidos:int,
     * tokens_entrada:int, tokens_saida:int, divergencias:list<string>}
     */
    public function avaliar(string $arquivoId, string $banca, callable $log): array
    {
        $r = ['questoes' => 0, 'disciplina' => 0, 'assunto' => 0, 'pedidos' => 0, 'tokens_entrada' => 0, 'tokens_saida' => 0, 'divergencias' => []];
        if (!$this->ia) throw new \RuntimeException('IA desligada');
        $texto = $this->acervo->texto($arquivoId);
        if ($texto === null) throw new \RuntimeException("caderno $arquivoId sem texto");
        $formato = null;
        $lista = RegrasQuestoes::separar($banca, $texto, $formato);
        foreach ($lista as $k => $q) $lista[$k]['hash'] = RegrasQuestoes::hash($q['texto']);
        $gabarito = $this->questoes->prontas(array_column($lista, 'hash'));
        $lista = array_values(array_filter($lista, fn($q) => isset($gabarito[$q['hash']])));
        $inicio = time();
        foreach (array_chunk($lista, RegrasQuestoes::POR_PEDIDO) as $qs) {
            $cls = $this->classificarGrupo($banca, $qs, [], $r, $log, $inicio, 900) ?? [];
            foreach ($qs as $q) {
                $g = $gabarito[$q['hash']];
                $x = $cls[$q['n']] ?? ['disciplina' => null, 'assunto' => null];
                $r['questoes']++;
                $okd = $x['disciplina'] === $g['disciplina'];
                $r['disciplina'] += $okd ? 1 : 0;
                $r['assunto'] += $okd && $x['assunto'] === $g['assunto'] ? 1 : 0;
                if (!$okd || $x['assunto'] !== $g['assunto']) $r['divergencias'][] = "{$q['n']}: {$g['disciplina']}/{$g['assunto']} x " . ($x['disciplina'] ?? '-') . '/' . ($x['assunto'] ?? '-');
            }
        }
        return $r;
    }

    /**
     * Um pedido à IA. Em limite por minuto ou sobrecarga, espera o que o provedor pediu (20 s se não disse, até 65 s) e tenta
     * mais duas vezes, dentro do tempo da rodada. Cota diária estourada não é repetida: só amanhã.
     * @return array{texto:string, entrada:int, saida:int}
     */
    private function enviar(string $prompt, array &$r, callable $log, int $inicio, int $limiteSegundos): array
    {
        for ($tentativa = 1; ; $tentativa++) {
            $this->questoes->contarPedido();
            $r['pedidos']++;
            try {
                $resp = $this->ia->enviar($prompt);
                $this->questoes->contarTokens($resp['entrada'], $resp['saida']);
                $r['tokens_entrada'] = ($r['tokens_entrada'] ?? 0) + $resp['entrada'];
                $r['tokens_saida'] = ($r['tokens_saida'] ?? 0) + $resp['saida'];
                return $resp;
            } catch (ErroIa $e) {
                $espera = $e->esperarSegundos ?? 20;
                if (!$e->sobrecarga || $e->diaria || $tentativa >= 3 || $espera > 65 || time() - $inicio + $espera > $limiteSegundos) throw $e;
                $log('questões: ' . $e->getMessage() . " Nova tentativa em $espera s.");
                $this->dormir ? ($this->dormir)($espera) : sleep($espera);
            }
        }
    }

    private function fechar(array $r): array
    {
        if ($r['cadernos'] > 0) {
            try { $this->questoes->atualizarResumos(); } catch (\Throwable) { /* a próxima rodada atualiza */ }
        }
        return $r;
    }

    /**
     * Gabarito do caderno, a partir dos arquivos de gabarito do mesmo concurso já com texto, lidos por tipo: o definitivo,
     * o sem indicação e o preliminar, cada um pareado com o caderno à parte. A resposta em uso é a do definitivo, senão a
     * do gabarito sem indicação, senão a do preliminar; a do preliminar fica guardada também, para mostrar as alteradas.
     * @return array<int, array{gabarito:?string, gabarito_fonte:?string, gabarito_preliminar:?string}>
     */
    private function gabarito(array $caderno, array $numeros): array
    {
        if (!$this->itens) return [];
        // os mesmos arquivos de gabarito servem a todos os cadernos do concurso: lidos uma vez por rodada (a Câmara 2023
        // da FGV tem 18 arquivos de gabarito; sem isso, cada caderno relia todos do armazenamento)
        $chave = $caderno['banca'] . ':' . $caderno['evento'];
        if (!isset($this->gabaritosLidos[$chave])) {
            $secoesLidas = ['definitivo' => [], 'gabarito' => [], 'preliminar' => []];
            foreach ($this->itens->gabaritos((string)$caderno['banca'], (string)$caderno['evento']) as $g) {
                $t = $this->acervo->texto((string)$g['id']);
                if ($t === null) continue;
                $fonte = RegrasQuestoes::fonteDoGabarito((string)($g['tipo'] ?? ''));
                foreach (RegrasQuestoes::lerGabarito($t) as $s) $secoesLidas[$fonte][] = $s + ['rotulo' => (string)$g['descricao']];
            }
            if (count($this->gabaritosLidos) >= 50) array_shift($this->gabaritosLidos);
            $this->gabaritosLidos[$chave] = $secoesLidas;
        }
        $secoes = $this->gabaritosLidos[$chave];
        $pares = [];
        foreach ($secoes as $fonte => $lista) {
            // certo/errado pelo formato detectado no caderno (antes, pela banca: errava a Cebraspe de múltipla escolha e a Quadrix de certo/errado)
            $ce = ($caderno['formato'] ?? null) !== null ? $caderno['formato'] === 'certo_errado' : $caderno['banca'] === 'cebraspe';
            $pares[$fonte] = $lista ? (RegrasQuestoes::parearGabarito((string)($caderno['descricao'] ?? ''), $numeros, $ce, $lista) ?? []) : [];
        }
        return RegrasQuestoes::combinarGabaritos($numeros, $pares);
    }

    /** Tenta de novo o gabarito de cadernos cujas questões ficaram sem (o gabarito costuma ser lido depois da prova). */
    public function completarGabaritos(int $n = 20): int
    {
        if (!$this->itens) return 0;
        $feitos = 0;
        foreach ($this->itens->semGabarito($n) as $c) {
            $texto = $this->acervo->texto((string)$c['id']);
            $formato = null;
            $numeros = $texto === null ? [] : array_column(RegrasQuestoes::separar((string)$c['banca'], $texto, $formato), 'n');
            $c['formato'] = $formato;
            $resp = $numeros ? $this->gabarito($c, $numeros) : [];
            $this->itens->definirGabarito((string)$c['id'], $resp, $c['questoes_base'] ?? null);
            if ($resp) $feitos++;
        }
        return $feitos;
    }
}
