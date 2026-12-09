<?php
declare(strict_types=1);

namespace DizTudo\Application;

use DizTudo\Domain\RegrasAcervo;
use DizTudo\Infra\Armazenamento\ClienteS3;
use DizTudo\Infra\Cebraspe\ClienteCebraspe;
use DizTudo\Infra\Download\Baixador;
use DizTudo\Infra\Cesgranrio\ClienteCesgranrio;
use DizTudo\Infra\EstudeGratis\ClienteEstudeGratis;
use DizTudo\Infra\Fgv\ClienteFgv;
use DizTudo\Infra\Ibfc\ClienteIbfc;
use DizTudo\Infra\Oficial\ClienteOficial;
use DizTudo\Infra\Oficial\ComIdInstavel;
use DizTudo\Infra\Oficial\ComDadosDoConcurso;
use DizTudo\Infra\Pdf\ExtratorPdf;
use DizTudo\Infra\Quadrix\ClienteQuadrix;
use DizTudo\Repository\AcervoRepository;

/**
 * Acervo de provas da Cebraspe: copia o catálogo oficial (concursos e arquivos) e extrai, aos poucos,
 * o texto dos cadernos de prova objetiva e dos gabaritos. Roda pelo cron do servidor (bin/acervo.php).
 */
final class AcervoService
{
    public const FASES = ['encerrado', 'em-andamento', 'inscricoes-abertas', 'novos'];

    public function __construct(
        private readonly ClienteCebraspe $banca,
        private readonly AcervoRepository $acervo,
        private readonly ExtratorPdf $pdf,
        /**
         * Armazenamento por banca (cada projeto do Neon guarda até 5 GB no plano gratuito): um ClienteS3 ou, para bancas
         * grandes, vários depósitos em sequência ([1 => ClienteS3, 2 => ClienteS3]), usados à medida que o anterior enche.
         * @var array<string, ClienteS3|array<int,ClienteS3>>
         */
        private readonly array $armazenamentos = [],
        private readonly ?ClienteFgv $fgv = null,
        private readonly ?ClienteEstudeGratis $agregador = null,
        private readonly ?ClienteQuadrix $quadrix = null,
        private readonly int $limiteBytes = 4_700_000_000,
        private readonly ?ClienteCesgranrio $cesgranrio = null,
        private readonly ?ClienteIbfc $ibfc = null,
        /** Sites oficiais lidos página a página, por banca (IADES...). @var array<string, ClienteOficial> */
        private readonly array $oficiais = [],
    ) {
    }

    /** @return array{eventos:int, arquivos:int, falhas:list<string>} */
    public function sincronizarCatalogo(callable $log, int $limiteSegundos = 3000, bool $retomar = true): array
    {
        $inicio = time();
        $eventos = 0;
        $arquivos = 0;
        $falhas = [];
        $recentes = $retomar ? $this->acervo->atualizadosDesde(20, 'cebraspe') : [];
        foreach (self::FASES as $fase) {
            foreach ($this->banca->listar($fase) as $resumo) {
                if (time() - $inicio > $limiteSegundos) { $falhas[] = 'tempo esgotado'; break 2; }
                $codigo = (string)($resumo['eventoURL'] ?? '');
                if ($codigo === '' || isset($recentes[$codigo])) continue;
                try {
                    try { $d = $this->banca->detalhar($codigo) ?? $resumo; }
                    catch (\RuntimeException $e) { $d = $resumo; }   // a API da banca falha em alguns concursos antigos; vale o resumo da lista
                    $lista = [];
                    $fontes = [[$d['arquivosGabarito'] ?? [], false], [$d['arquivosEdital'] ?? [], true]];
                    foreach ($fontes as [$arquivosFonte, $ehEdital]) {
                        foreach ($arquivosFonte as $a) {
                            $nome = (string)($a['nomeArquivo'] ?? '');
                            if ($nome === '' || isset($lista[$nome])) continue;
                            $desc = (string)($a['descricaoArquivo'] ?? '');
                            $tipo = $ehEdital ? RegrasAcervo::tipoEdital($desc) : RegrasAcervo::tipo($desc);
                            $lista[$nome] = ['nome_arquivo' => $nome, 'descricao' => $desc, 'tipo' => $tipo,
                                'data_arquivo' => RegrasAcervo::data($a['dataArquivo'] ?? null), 'url' => RegrasAcervo::url($codigo, $nome)]
                                + RegrasAcervo::statusInicial($tipo, $nome);
                        }
                    }
                    $this->acervo->gravarEvento([
                        'codigo' => $codigo, 'id_evento' => $d['idEvento'] ?? null, 'nome' => $d['eventoNomeCompleto'] ?? null,
                        'nome_abreviado' => $d['eventoNomeAbreviado'] ?? null, 'ano' => $d['eventoAno'] ?? null, 'fase' => $fase,
                        'cargos' => $d['eventoCargos'] ?? null,
                    ], array_values($lista));
                    $eventos++;
                    $arquivos += count($lista);
                } catch (\Throwable $e) {
                    $falhas[] = "$codigo: " . $e->getMessage();
                    $log("falha em $codigo: " . $e->getMessage());
                }
            }
        }
        return ['eventos' => $eventos, 'arquivos' => $arquivos, 'falhas' => $falhas];
    }

    /** Catálogo da FGV: concursos do portal, PDFs de cada página do concurso e dos seus editais. */
    public function sincronizarFgv(callable $log, int $limiteSegundos = 3000, bool $retomar = true): array
    {
        if (!$this->fgv) return ['eventos' => 0, 'arquivos' => 0, 'falhas' => []];
        $inicio = time();
        $r = ['eventos' => 0, 'arquivos' => 0, 'falhas' => []];
        $recentes = $retomar ? $this->acervo->atualizadosDesde(20, 'fgv') : [];
        foreach ($this->fgv->listar() as $codigo) {
            if (time() - $inicio > $limiteSegundos) { $r['falhas'][] = 'tempo esgotado'; break; }
            if (isset($recentes[$codigo])) continue;
            try {
                $d = $this->fgv->detalhar($codigo);
                $lista = [];
                foreach ($d['arquivos'] as $a) {
                    $tipo = RegrasAcervo::tipoFgv($a['rotulo'], $a['contexto']);
                    $lista[] = ['nome_arquivo' => $a['nome_arquivo'], 'descricao' => $a['descricao'], 'tipo' => $tipo, 'data_arquivo' => null,
                        'url' => $a['url']] + RegrasAcervo::statusInicial($tipo, $a['nome_arquivo']);
                }
                $this->acervo->gravarEvento(['codigo' => $codigo, 'id_evento' => null, 'nome' => $d['nome'], 'nome_abreviado' => null,
                    'ano' => RegrasAcervo::anoFgv($codigo), 'fase' => $d['situacao'], 'cargos' => null], $lista, 'fgv');
                $r['eventos']++;
                $r['arquivos'] += count($lista);
            } catch (\Throwable $e) {
                $r['falhas'][] = "$codigo: " . $e->getMessage();
                $log("falha em fgv/$codigo: " . $e->getMessage());
            }
        }
        return $r;
    }

    /** Catálogo da Quadrix pelo site oficial (concursos encerrados e seus anexos). */
    public function sincronizarQuadrix(callable $log, int $limiteSegundos = 3000, bool $retomar = true): array
    {
        if (!$this->quadrix) return ['eventos' => 0, 'arquivos' => 0, 'falhas' => []];
        $inicio = time();
        $r = ['eventos' => 0, 'arquivos' => 0, 'falhas' => []];
        $recentes = $retomar ? $this->acervo->atualizadosDesde(20, 'quadrix') : [];
        foreach ($this->quadrix->listar() as $c) {
            if (time() - $inicio > $limiteSegundos) { $r['falhas'][] = 'tempo esgotado'; break; }
            if (isset($recentes[$c['codigo']])) continue;
            try {
                $d = $this->quadrix->concurso($c['codigo']);
                $lista = [];
                $anos = [];
                foreach ($d['arquivos'] as $a) {
                    if ($a['data']) $anos[] = (int)substr($a['data'], 0, 4);
                    $lista[] = ['nome_arquivo' => $a['nome_arquivo'], 'descricao' => $a['rotulo'], 'tipo' => $a['tipo'],
                        'data_arquivo' => $a['data'], 'url' => $a['url']] + RegrasAcervo::statusInicial($a['tipo'], $a['nome_arquivo']);
                }
                $this->acervo->gravarEvento(['codigo' => $c['codigo'], 'id_evento' => (string)$c['numero'], 'nome' => $d['nome'],
                    'nome_abreviado' => null, 'ano' => $anos ? min($anos) : null, 'fase' => $c['fase'] ?? 'encerrado', 'cargos' => null], $lista, 'quadrix');
                $r['eventos']++;
                $r['arquivos'] += count($lista);
            } catch (\Throwable $e) {
                $r['falhas'][] = "{$c['codigo']}: " . $e->getMessage();
                $log("falha em quadrix/{$c['codigo']}: " . $e->getMessage());
            }
        }
        return $r;
    }

    /**
     * Catálogo oficial da Cesgranrio (portal com API JSON, concursos de 2023 em diante). Código do evento: "portal-{id}",
     * para não se confundir com os códigos do agregador, que cobre os concursos antigos da mesma banca.
     * @return array{eventos:int, arquivos:int, falhas:list<string>}
     */
    public function sincronizarCesgranrio(callable $log, int $limiteSegundos = 3000, bool $retomar = true): array
    {
        $r = ['eventos' => 0, 'arquivos' => 0, 'falhas' => []];
        if (!$this->cesgranrio) return $r;
        $inicio = time();
        $recentes = $retomar ? $this->acervo->atualizadosDesde(20, 'cesgranrio') : [];
        foreach ($this->cesgranrio->listar() as $c) {
            if (time() - $inicio > $limiteSegundos) { $r['falhas'][] = 'tempo esgotado'; break; }
            $codigo = 'portal-' . $c['id'];
            if (isset($recentes[$codigo])) continue;
            try {
                $lista = [];
                foreach ($this->cesgranrio->arquivos($c['id']) as $a) {
                    $lista[] = ['nome_arquivo' => $a['nome_arquivo'], 'descricao' => $a['rotulo'], 'tipo' => $a['tipo'],
                        'data_arquivo' => $a['data'], 'url' => $a['url']] + RegrasAcervo::statusInicial($a['tipo'], $a['nome_arquivo']);
                }
                $ano = $c['inicio'] ? (int)substr($c['inicio'], 0, 4) : null;
                $this->acervo->gravarEvento(['codigo' => $codigo, 'id_evento' => (string)$c['id'], 'nome' => $c['nome'] ?: $codigo,
                    'nome_abreviado' => null, 'ano' => $ano, 'fase' => ($c['fim'] ?? '') > date('Y-m-d') ? 'em-andamento' : 'encerrado', 'cargos' => null], $lista, 'cesgranrio');
                $r['eventos']++;
                $r['arquivos'] += count($lista);
            } catch (\Throwable $e) {
                $r['falhas'][] = "$codigo: " . $e->getMessage();
                $log("falha em cesgranrio/$codigo: " . $e->getMessage());
            }
        }
        return $r;
    }

    /**
     * Catálogo oficial do IBFC (concursos abertos, em andamento e finalizados do portal selecao.net.br). Concursos sem anexos (os anteriores a 2023)
     * entram vazios, só para não serem relidos a cada execução: as provas deles vêm do agregador. Código do evento: "portal-{id}".
     * @return array{eventos:int, arquivos:int, falhas:list<string>}
     */
    public function sincronizarIbfc(callable $log, int $limiteSegundos = 3000, bool $retomar = true): array
    {
        $r = ['eventos' => 0, 'arquivos' => 0, 'falhas' => []];
        if (!$this->ibfc) return $r;
        $inicio = time();
        $recentes = $retomar ? $this->acervo->atualizadosDesde(20, 'ibfc') : [];
        foreach ($this->ibfc->listar() as $id => ['fase' => $fase, 'nome' => $nomeLista]) {
            if (time() - $inicio > $limiteSegundos) { $r['falhas'][] = 'tempo esgotado'; break; }
            $codigo = 'portal-' . $id;
            if (isset($recentes[$codigo])) continue;
            try {
                $d = $this->ibfc->concurso($id);
                $lista = [];
                $anos = [];
                foreach ($d['arquivos'] as $a) {
                    if ($a['data']) $anos[] = (int)substr($a['data'], 0, 4);
                    $lista[] = ['nome_arquivo' => $a['nome_arquivo'], 'descricao' => $a['rotulo'], 'tipo' => $a['tipo'],
                        'data_arquivo' => $a['data'], 'url' => $a['url']] + RegrasAcervo::statusInicial($a['tipo'], $a['nome_arquivo']);
                }
                $this->acervo->gravarEvento(['codigo' => $codigo, 'id_evento' => (string)$id, 'nome' => $d['nome'] ?: ($nomeLista ?: "IBFC $id"),
                    'nome_abreviado' => null, 'ano' => $anos ? min($anos) : null, 'fase' => $fase, 'cargos' => null], $lista, 'ibfc');
                $r['eventos']++;
                $r['arquivos'] += count($lista);
            } catch (\Throwable $e) {
                $r['falhas'][] = "$codigo: " . $e->getMessage();
                $log("falha em ibfc/$codigo: " . $e->getMessage());
            }
        }
        return $r;
    }

    public function temOficial(string $banca): bool
    {
        return isset($this->oficiais[$banca]);
    }

    /**
     * Catálogo de uma banca pelo site oficial (ClienteOficial). Código do evento: "portal-{id}", para não se confundir com os
     * códigos do agregador. Ano: o da data mais antiga dos arquivos; concursos anteriores a OFICIAL_DESDE_ANO ficam de fora
     * (vêm do agregador). Em site que embaralha o id da lista (ComIdInstavel), o código sai do id fixo da página do concurso e
     * o que evita reler um concurso é o nome dele. @return array{eventos:int, arquivos:int, falhas:list<string>}
     */
    public function sincronizarOficial(string $banca, callable $log, int $limiteSegundos = 3000, bool $retomar = true): array
    {
        $r = ['eventos' => 0, 'arquivos' => 0, 'falhas' => []];
        $cliente = $this->oficiais[$banca] ?? null;
        if (!$cliente) return $r;
        $inicio = time();
        $recentes = $retomar ? $this->acervo->atualizadosDesde(48, $banca) : [];
        $instavel = $cliente instanceof ComIdInstavel;
        $nomesRecentes = $instavel && $retomar ? $this->acervo->nomesAtualizadosDesde(48, $banca) : [];
        $vistos = $this->acervo->oficialVistos($banca);   // deixados de fora há menos de 30 dias
        $antigos = 0;
        $fora = [];
        try {
            $lista = $cliente->listar();
        } catch (\Throwable $e) {
            // site fora do ar ou recusando: registra e deixa o agregador seguir
            $log("falha ao ler a lista do site oficial de $banca: " . $e->getMessage());
            $r['falhas'][] = 'lista: ' . $e->getMessage();
            return $r;
        }
        foreach ($lista as $id => $item) {
            ['nome' => $nome, 'fase' => $fase] = $item;
            $anoLista = $item['ano'] ?? null;   // sites em que o código do concurso traz o ano (FCC)
            if (time() - $inicio > $limiteSegundos) { $r['falhas'][] = 'tempo esgotado'; break; }
            $codigo = 'portal-' . $id;
            // o que reconhece o concurso entre uma leitura e outra: o id do site ou, se ele muda, o nome (null: sem como reconhecer)
            $chave = $instavel ? $cliente->chaveDaLista((string)$nome) : (string)$id;
            if ($instavel ? ($chave !== null && (isset($vistos[$chave]) || isset($nomesRecentes[(string)$nome]))) : (isset($recentes[$codigo]) || isset($vistos[$chave]))) continue;
            if (count($fora) >= 50) { $this->acervo->marcarOficialVistos($banca, $fora); $fora = []; }
            // ano já conhecido pela lista e fora do período: nem abre a página do concurso
            if ($anoLista !== null && !RegrasAcervo::aceitaDoOficial($banca, (int)$anoLista)) { if ($chave !== null) $fora[$chave] = 'anterior'; continue; }
            try {
                $dados = $cliente instanceof ComDadosDoConcurso ? $cliente->concurso((string)$id) : null;
                if ($cliente instanceof ComDadosDoConcurso && $dados === null) { if ($chave !== null) $fora[$chave] = 'inexistente'; continue; }   // número sem concurso
                $arquivos = $dados['arquivos'] ?? $cliente->arquivos((string)$id);
                if (!$arquivos && trim((string)$nome) === '' && !$dados) { if ($chave !== null) $fora[$chave] = 'inexistente'; continue; }   // código sem concurso
                if ($instavel) {
                    $fixo = $cliente->idEstavel($arquivos);
                    if ($fixo === null) continue;   // ainda sem arquivo: não há id fixo; entra quando o primeiro arquivo for publicado
                    $id = $fixo;
                    $codigo = 'portal-' . $fixo;
                }
                $nome = ($dados['nome'] ?? '') ?: $nome;
                $fase = ($dados['fase'] ?? '') ?: $fase;
                $anos = array_map(fn($a) => (int)substr((string)$a['data'], 0, 4), array_filter($arquivos, fn($a) => !empty($a['data'])));
                $anos = array_filter($anos, fn($a) => $a >= 1990 && $a <= (int)date('Y') + 1);
                $ano = $dados['ano'] ?? $anoLista ?? ($anos ? min($anos) : null);
                if (!RegrasAcervo::aceitaDoOficial($banca, $ano)) {
                    if ($chave !== null) $fora[$chave] = 'anterior';
                    // lista por número (do mais novo ao mais antigo): muitos seguidos fora do período = acabaram os recentes
                    if ($cliente instanceof ComDadosDoConcurso && ++$antigos >= 30) break;
                    continue;
                }
                $antigos = 0;
                $lista = [];
                foreach ($arquivos as $a) {
                    $lista[] = ['nome_arquivo' => $a['nome_arquivo'], 'descricao' => $a['rotulo'], 'tipo' => $a['tipo'],
                        'data_arquivo' => $a['data'], 'url' => $a['url']] + RegrasAcervo::statusInicial($a['tipo'], $a['nome_arquivo']);
                }
                $this->acervo->gravarEvento(['codigo' => $codigo, 'id_evento' => (string)$id, 'nome' => $nome ?: $codigo, 'nome_abreviado' => null,
                    'ano' => $ano, 'fase' => $fase, 'cargos' => null], $lista, $banca);
                $r['eventos']++;
                $r['arquivos'] += count($lista);
            } catch (\Throwable $e) {
                $r['falhas'][] = "$codigo: " . $e->getMessage();
                $log("falha em $banca/$codigo: " . $e->getMessage());
            }
        }
        if ($fora) $this->acervo->marcarOficialVistos($banca, $fora);
        return $r;
    }

    /**
     * Catálogo de uma banca pelo agregador Estude Grátis (para bancas que não publicam as provas, como a FCC).
     * Cada prova do agregador vira um "evento" (código = endereço da prova no agregador).
     */
    public function sincronizarAgregador(string $banca, callable $log, int $limiteSegundos = 3000, bool $retomar = true): array
    {
        if (!$this->agregador) return ['eventos' => 0, 'arquivos' => 0, 'falhas' => []];
        $inicio = time();
        $r = ['eventos' => 0, 'arquivos' => 0, 'falhas' => []];
        $recentes = $retomar ? $this->acervo->atualizadosDesde(20 * 24, $banca) : [];   // a lista do agregador muda pouco
        $provas = [];   // a mesma prova pode estar em mais de uma tag da banca: conta uma vez só
        foreach (RegrasAcervo::tagsAgregador($banca) as $tag) foreach ($this->agregador->listar($tag) as $p) $provas[$p['slug']] ??= $p;
        foreach ($provas as $p) {
            if (time() - $inicio > $limiteSegundos) { $r['falhas'][] = 'tempo esgotado'; break; }
            if (isset($recentes[$p['slug']]) || !RegrasAcervo::aceitaDoAgregador($banca, $p['ano'])) continue;
            try {
                $lista = [];
                foreach ($this->agregador->arquivos($p['slug']) as $a) {
                    $lista[] = ['nome_arquivo' => $a['nome_arquivo'], 'descricao' => $p['titulo'] . ' – ' . $a['rotulo'] . ' (via Estude Grátis)',
                        'tipo' => $a['tipo'], 'data_arquivo' => null, 'url' => $a['url']] + RegrasAcervo::statusInicial($a['tipo'], $a['nome_arquivo']);
                }
                $this->acervo->gravarEvento(['codigo' => $p['slug'], 'id_evento' => null, 'nome' => $p['titulo'], 'nome_abreviado' => null,
                    'ano' => $p['ano'], 'fase' => 'encerrado', 'cargos' => null], $lista, $banca);
                $r['eventos']++;
                $r['arquivos'] += count($lista);
            } catch (\Throwable $e) {
                $r['falhas'][] = "{$p['slug']}: " . $e->getMessage();
                $log("falha em $banca/{$p['slug']}: " . $e->getMessage());
            }
        }
        return $r;
    }

    /**
     * Processa até $n arquivos da fila: guarda o PDF no armazenamento (todos os tipos) e extrai o texto (provas objetivas,
     * gabaritos e editais). Trabalha em lotes de $simultaneos arquivos: downloads e gravações no armazenamento em paralelo,
     * extração em sequência e banco em lote. Arquivos com endereço especial (com "#", como as provas da Fundatec, que saem
     * de um formulário) são baixados pelo cliente da banca, um de cada vez.
     * @return array{pdfs:int, textos:int, falhas:int, tempos:array<string,float>}
     */
    public function processar(int $n, callable $log, int $limiteSegundos = 240, ?string $soBanca = null, int $simultaneos = 6): array
    {
        $inicio = time();
        $r = ['pdfs' => 0, 'textos' => 0, 'falhas' => 0];
        $tempos = ['fila' => 0.0, 'baixar' => 0.0, 'guardar' => 0.0, 'extrair' => 0.0, 'banco' => 0.0];
        $marca = microtime(true);
        $passo = function (string $etapa) use (&$tempos, &$marca): void { $agora = microtime(true); $tempos[$etapa] += $agora - $marca; $marca = $agora; };
        // bancas podem dividir o mesmo armazenamento (mesmo objeto ClienteS3): o espaço usado é somado por armazenamento
        $depositos = [];
        foreach ($this->armazenamentos as $b => $s) $depositos[$b] = $s instanceof ClienteS3 ? [1 => $s] : $s;
        $usados = [];
        foreach ($depositos as $b => $lista) {
            foreach ($lista as $num => $s) $usados[spl_object_id($s)] = ($usados[spl_object_id($s)] ?? 0) + $this->acervo->bytesGuardados($b, $num);
        }
        $fila = $this->acervo->pendentes($n, array_keys($this->armazenamentos), $this->pdf->disponivel(), $soBanca);
        $passo('fila');
        foreach (array_chunk($fila, max(1, $simultaneos)) as $lote) {
            if (time() - $inicio > $limiteSegundos) break;
            // 1. o que cada arquivo precisa e quem baixa
            $itens = [];
            foreach ($lote as $a) {
                $id = (string)$a['id'];
                $banca = (string)$a['banca'];
                $querPdf = !empty($depositos[$banca]) && $a['pdf_status'] === 'pendente';
                $querTexto = $a['status'] === 'pendente' && $this->pdf->disponivel();
                if (!$querPdf && !$querTexto) continue;
                if ($querPdf && $this->acervo->reaproveitar($id, (string)$a['url'])) { $r['pdfs']++; continue; }
                $itens[$id] = ['a' => $a, 'querPdf' => $querPdf, 'querTexto' => $querTexto, 'cliente' => $this->clienteDe($banca, (string)$a['url'])];
            }
            $passo('banco');
            if (!$itens) continue;
            // 2. downloads: em paralelo os endereços comuns; os especiais pelo cliente da banca
            $pedidos = [];
            $baixados = [];
            foreach ($itens as $id => $it) {
                $id = (string)$id;
                $url = (string)$it['a']['url'];
                if (!RegrasAcervo::urlPermitida($url)) { $baixados[$id] = new \RuntimeException('endereço fora do site permitido'); continue; }
                if (str_contains($url, '#')) {
                    try { $baixados[$id] = $it['cliente']->baixar($url)['bytes']; } catch (\Throwable $e) { $baixados[$id] = $e; }
                    continue;
                }
                $pedidos[$id] = ['url' => $url, 'seguir' => $it['cliente'] instanceof ClienteOficial];
            }
            $baixados += Baixador::varios($pedidos, $simultaneos);
            $passo('baixar');
            // 3. conferência do conteúdo e falhas de download
            foreach ($itens as $id => $it) {
                $id = (string)$id;
                $b = $baixados[$id] ?? new \RuntimeException('não baixado');
                if (is_string($b) && !str_starts_with($b, "PK\x03\x04") && !str_starts_with($b, '%PDF')) $b = new \RuntimeException('o arquivo não é um PDF');
                if ($b instanceof \Throwable) {
                    if ($it['querTexto']) $this->acervo->registrarFalha($id, $b->getMessage());
                    if ($it['querPdf']) $this->acervo->falhaPdf($id, $b->getMessage());
                    $log("falha ao baixar {$it['a']['evento']}/{$it['a']['nome_arquivo']}: " . $b->getMessage());
                    $r['falhas']++;
                    unset($itens[$id]);
                    continue;
                }
                $itens[$id]['bytes'] = $b;
                $itens[$id]['zip'] = str_starts_with($b, "PK\x03\x04");
                $itens[$id]['sha'] = hash('sha256', $b);
            }
            $passo('banco');
            // 4. o mesmo conteúdo já guardado (mesmo sha256 em outro concurso ou banca): liga ao documento, sem gravar de novo
            $existentes = $this->acervo->documentosPorSha(array_values(array_map(fn($it) => $it['sha'], array_filter($itens, fn($it) => $it['querPdf']))));
            $ligar = [];
            $textoPronto = [];
            foreach ($itens as $id => $it) {
                $id = (string)$id;
                $doc = $it['querPdf'] ? ($existentes[$it['sha']] ?? null) : null;
                if ($doc === null) continue;
                $ligar[$id] = (string)$doc['id'];
                $itens[$id]['querPdf'] = false;
                $itens[$id]['objeto'] = (string)$doc['objeto'];
                $itens[$id]['deposito'] = (int)$doc['deposito'];
                $itens[$id]['documento_banca'] = (string)$doc['banca'];
                if ($it['querTexto'] && in_array($doc['texto_armazenado'], [true, 't', 'true', '1'], true)) { $itens[$id]['querTexto'] = false; $textoPronto[] = $id; }
            }
            $this->acervo->ligarDocumentos($ligar);
            $this->acervo->textosJaExtraidos($textoPronto);
            $r['pdfs'] += count($ligar);
            $r['textos'] += count($textoPronto);
            // 5. PDFs no armazenamento, em paralelo por depósito
            $porDeposito = [];
            foreach ($itens as $id => $it) {
                $id = (string)$id;
                if (!$it['querPdf']) continue;
                $banca = (string)$it['a']['banca'];
                $num = null;
                foreach ($depositos[$banca] as $k => $cand) {
                    if ($usados[spl_object_id($cand)] + strlen($it['bytes']) <= $this->limiteBytes) { $num = $k; break; }
                }
                if ($num === null) { $this->acervo->falhaPdf($id, 'limite de armazenamento atingido', true); continue; }
                $s3 = $depositos[$banca][$num];
                $usados[spl_object_id($s3)] += strlen($it['bytes']);   // reserva o espaço já; devolve se falhar
                $objeto = $banca . '/' . $it['a']['evento'] . '/' . $it['a']['nome_arquivo'];
                $itens[$id]['objeto'] = $objeto;
                $itens[$id]['deposito'] = $num;
                $porDeposito[spl_object_id($s3)]['s3'] = $s3;
                $porDeposito[spl_object_id($s3)]['itens'][$id] = $objeto;
            }
            $guardados = [];
            foreach ($porDeposito as ['s3' => $s3, 'itens' => $objs]) {
                $corpos = [];
                foreach ($objs as $id => $o) $corpos[$o] = [$itens[$id]['bytes'], $itens[$id]['zip'] ? 'application/zip' : 'application/pdf'];
                $res = method_exists($s3, 'guardarVarios') ? $s3->guardarVarios($corpos, $simultaneos) : self::guardarUmAUm($s3, $corpos);
                foreach ($objs as $id => $o) {
                    $id = (string)$id;
                    if (($res[$o] ?? null) === true) {
                        $guardados[] = ['id' => (string)$id, 'objeto' => $o, 'bytes' => strlen($itens[$id]['bytes']), 'sha256' => $itens[$id]['sha'],
                            'deposito' => $itens[$id]['deposito'], 'banca' => (string)$itens[$id]['a']['banca']];
                        continue;
                    }
                    $erro = $res[$o] instanceof \Throwable ? $res[$o]->getMessage() : 'falha ao guardar';
                    $usados[spl_object_id($s3)] -= strlen($itens[$id]['bytes']);
                    $itens[$id]['objeto'] = null;
                    $this->acervo->falhaPdf((string)$id, $erro);
                    $log("falha ao guardar {$itens[$id]['a']['evento']}/{$itens[$id]['a']['nome_arquivo']}: $erro");
                    $r['falhas']++;
                }
            }
            $passo('guardar');
            $this->acervo->gravarPdfs($guardados);
            $r['pdfs'] += count($guardados);
            $passo('banco');
            // 6. extração (em sequência: usa o processador) e textos em lote
            $textos = [];
            foreach ($itens as $id => $it) {
                $id = (string)$id;
                if (!$it['querTexto']) continue;
                try {
                    $t = $it['zip'] ? $this->extrairZip($it['bytes']) : $this->pdf->extrair($it['bytes']);
                    if (mb_strlen($t['texto']) < 50) throw new \RuntimeException('PDF sem texto (provavelmente digitalizado)');
                    $textos[] = ['id' => (string)$id, 'texto' => $t['texto'], 'paginas' => $t['paginas'], 'bytes' => strlen($it['bytes']), 'sha256' => $it['sha'],
                        'banca' => (string)$it['a']['banca'], 'tipo' => $it['a']['tipo'] ?? null,
                        'objeto' => $it['objeto'] ?? ($it['a']['objeto'] ?? null), 'deposito' => (int)($it['deposito'] ?? ($it['a']['deposito'] ?? 1)),
                        'documento_banca' => $it['documento_banca'] ?? ($it['a']['documento_banca'] ?? (string)$it['a']['banca'])];
                } catch (\Throwable $e) {
                    $this->acervo->registrarFalha((string)$id, $e->getMessage());
                    $log("falha ao extrair {$it['a']['evento']}/{$it['a']['nome_arquivo']}: " . $e->getMessage());
                    $r['falhas']++;
                }
            }
            $passo('extrair');
            try {
                $this->acervo->gravarTextos($textos, $simultaneos);
                $r['textos'] += count($textos);
            } catch (\Throwable $e) {
                $log('falha ao gravar textos do lote: ' . $e->getMessage());
                $r['falhas'] += count($textos);
            }
            $passo('guardar');
        }
        $r['tempos'] = array_map(fn($t) => round($t, 1), $tempos);
        return $r;
    }

    /** Cliente que baixa um endereço da banca (site oficial, portal próprio ou agregador). */
    private function clienteDe(string $banca, string $url): object
    {
        $oficial = $this->oficiais[$banca] ?? null;
        return match (true) {
            $oficial !== null && $oficial->atende($url) => $oficial,
            $banca === 'fgv' && $this->fgv !== null => $this->fgv,
            $banca === 'quadrix' && $this->quadrix !== null => $this->quadrix,
            (bool)preg_match('#^https://anexos(-r2|\.cdn)\.selecao\.net\.br/#', $url) && $this->quadrix !== null => $this->quadrix,   // IBFC: mesma plataforma
            str_starts_with($url, 'https://concursos.cesgranrio.org.br/') && $this->cesgranrio !== null => $this->cesgranrio,
            str_starts_with($url, 'https://www.estudegratis.com.br/') && $this->agregador !== null => $this->agregador,
            default => $this->banca,
        };
    }

    /** @param array<string, array{0:string,1:string}> $corpos @return array<string, true|\Throwable> */
    private static function guardarUmAUm(object $s3, array $corpos): array
    {
        $r = [];
        foreach ($corpos as $o => [$corpo, $tipo]) {
            try { $s3->guardar($o, $corpo, $tipo); $r[$o] = true; } catch (\Throwable $e) { $r[$o] = $e; }
        }
        return $r;
    }

    /**
     * Texto de todos os PDFs de um ZIP (a Quadrix publica os cadernos de um concurso juntos, um PDF por cargo),
     * cada um precedido do nome do arquivo. @return array{texto:string, paginas:int}
     */
    private function extrairZip(string $zip): array
    {
        if (!class_exists(\ZipArchive::class)) throw new \RuntimeException('o servidor não tem a extensão zip do PHP');
        $arq = tempnam(sys_get_temp_dir(), 'dzz');
        file_put_contents($arq, $zip);
        $z = new \ZipArchive();
        $aberto = false;
        try {
            if ($z->open($arq) !== true) throw new \RuntimeException('ZIP ilegível');
            $aberto = true;
            $partes = [];
            $paginas = 0;
            for ($i = 0; $i < $z->numFiles; $i++) {
                $nome = (string)$z->getNameIndex($i);
                if (!preg_match('/\.pdf$/i', $nome) || str_contains($nome, '__MACOSX')) continue;
                $conteudo = $z->getFromIndex($i);
                if (!is_string($conteudo) || !str_starts_with($conteudo, '%PDF')) continue;
                $t = $this->pdf->extrair($conteudo);
                $partes[] = '=== ' . basename($nome) . " ===\n" . $t['texto'];
                $paginas += $t['paginas'];
            }
            if (!$partes) throw new \RuntimeException('o ZIP não tem PDFs');
            return ['texto' => implode("\n\n", $partes), 'paginas' => $paginas];
        } finally {
            if ($aberto) $z->close();
            @unlink($arq);
        }
    }
}
