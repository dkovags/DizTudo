<?php
declare(strict_types=1);

namespace DizTudo\Repository;

use DizTudo\Domain\RegrasAcervo;
use DizTudo\Infra\Db\Database;
use DizTudo\Infra\Db\Json;

final class AcervoRepository
{
    /** Sufixo da chave do texto no armazenamento: mesma chave do PDF + ".txt.gz" (gzip), no mesmo depósito. */
    public const SUFIXO_TEXTO = '.txt.gz';

    /** @var array<string, array<int, object>>|\Closure|null banca → depósito → cliente S3 (ou função que os monta, sob demanda) */
    private array|\Closure|null $depositos = null;
    private bool $editaisNoArmazenamento = false;

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Liga o texto no armazenamento: textos novos de editais, provas, gabaritos e demais (editais podem ficar no banco com $editais = false) vão para o S3 da
     * banca, ao lado do PDF; a leitura vai ao S3 quando texto_armazenado = true. Sem isso, tudo segue no banco.
     * @param array<string, array<int, object>>|\Closure $depositos objetos com guardar() e ler() (ClienteS3)
     */
    public function usarArmazenamento(array|\Closure $depositos, bool $editais = true): void
    {
        $this->depositos = $depositos;
        $this->editaisNoArmazenamento = $editais;
    }

    /** Cliente S3 do depósito, ou null se o armazenamento não está ligado ou não tem esse depósito. */
    private function deposito(string $banca, int $num): ?object
    {
        if ($this->depositos instanceof \Closure) $this->depositos = ($this->depositos)();
        return $this->depositos[$banca][$num] ?? null;
    }

    /**
     * Banca dona do armazenamento onde o objeto está: o prefixo da chave ("ufg/..."), quando é uma banca com armazenamento.
     * Difere da banca do registro quando o PDF foi reaproveitado de outra banca (o agregador repete o mesmo arquivo).
     */
    private function dono(string $banca, ?string $objeto): string
    {
        if ($this->depositos instanceof \Closure) $this->depositos = ($this->depositos)();
        $prefixo = $objeto !== null ? strstr($objeto, '/', true) : false;
        return is_string($prefixo) && isset($this->depositos[$prefixo]) ? $prefixo : $banca;
    }

    private function vaiParaArmazenamento(?string $tipo): bool
    {
        return $this->depositos !== null && ($this->editaisNoArmazenamento || RegrasAcervo::categoria($tipo) !== 'edital');
    }

    /** Grava o concurso e seus arquivos de uma vez (uma consulta por concurso). Arquivos já extraídos não mudam. */
    public function gravarEvento(array $evento, array $arquivos, string $banca = 'cebraspe'): void
    {
        $this->db->execute(
            "insert into diztudo.acervo_eventos (banca, codigo, id_evento, nome, nome_abreviado, ano, fase, cargos, atualizado_em)
             values (?, ?, ?, ?, ?, ?, ?, ?::jsonb, now())
             on conflict (banca, codigo) do update set id_evento = excluded.id_evento, nome = excluded.nome,
               nome_abreviado = excluded.nome_abreviado, ano = excluded.ano, fase = excluded.fase, cargos = excluded.cargos, atualizado_em = now()",
            [$banca, $evento['codigo'], $evento['id_evento'], $evento['nome'], $evento['nome_abreviado'], $evento['ano'], $evento['fase'],
                Json::codificar($evento['cargos'])]);
        if (!$arquivos) return;
        $this->db->execute(
            "insert into diztudo.acervo_arquivos (banca, evento, nome_arquivo, descricao, tipo, data_arquivo, url, status, pdf_status)
             select ?, ?, a.nome_arquivo, a.descricao, a.tipo, a.data_arquivo::timestamptz, a.url, a.status, a.pdf_status
             from jsonb_to_recordset(?::jsonb) as a(nome_arquivo text, descricao text, tipo text, data_arquivo text, url text, status text, pdf_status text)
             on conflict (banca, evento, nome_arquivo) do update set descricao = excluded.descricao, tipo = excluded.tipo,
               data_arquivo = excluded.data_arquivo, url = excluded.url
             where diztudo.acervo_arquivos.status <> 'extraido'",
            [$banca, $evento['codigo'], Json::codificar($arquivos)]);
    }

    /** Quantos concursos da banca estão sem atualização há mais de $horas horas (marcados para revisitar). */
    public function desatualizados(string $banca, int $horas = 48): int
    {
        return (int)($this->db->one('select count(*) as n from diztudo.acervo_eventos where banca = ? and atualizado_em < now() - make_interval(hours => ?)',
            [$banca, $horas])['n'] ?? 0);
    }

    /** Concursos já atualizados nas últimas $horas horas (para retomar o catálogo de onde parou). @return array<string,true> */
    /** Concursos do site oficial deixados de fora há menos de 30 dias. @return array<string, true> */
    public function oficialVistos(string $banca): array
    {
        $r = [];
        try {
            foreach ($this->db->query("select id_site from diztudo.acervo_oficial_vistos where banca = ? and visto_em > now() - interval '30 days'", [$banca]) as $l) $r[$l['id_site']] = true;
        } catch (\Throwable) {
            // sem a migração 019: relê tudo, como antes
        }
        return $r;
    }

    /** @param array<string, string> $ids id no site => motivo */
    public function marcarOficialVistos(string $banca, array $ids): void
    {
        if (!$ids) return;
        $v = []; $p = [];
        foreach ($ids as $id => $motivo) { $v[] = '(?, ?, ?)'; array_push($p, $banca, (string)$id, $motivo); }
        try {
            $this->db->execute('insert into diztudo.acervo_oficial_vistos (banca, id_site, motivo) values ' . implode(', ', $v)
                . ' on conflict (banca, id_site) do update set motivo = excluded.motivo, visto_em = now()', $p);
        } catch (\Throwable) {
        }
    }

    public function atualizadosDesde(int $horas, string $banca = 'cebraspe'): array
    {
        $r = [];
        foreach ($this->db->query("select codigo from diztudo.acervo_eventos where banca = ? and atualizado_em > now() - (? || ' hours')::interval", [$banca, (string)$horas]) as $l) $r[$l['codigo']] = true;
        return $r;
    }

    /**
     * Fila: arquivos com texto a extrair ou PDF a guardar. Provas objetivas e gabaritos primeiro, mais recentes antes.
     * @param list<string> $bancasComPdf bancas com armazenamento configurado
     * @return list<array{id:string,banca:string,url:string,evento:string,nome_arquivo:string,status:string,pdf_status:string}>
     */
    /** $soBanca: uma banca ou várias separadas por vírgula ("vunesp,funrio"). */
    public function pendentes(int $n, array $bancasComPdf, bool $comTexto = true, ?string $soBanca = null): array
    {
        // Revezamento entre bancas: numera a fila de cada banca pela prioridade e intercala (1º de cada, 2º de cada...),
        // para todas avançarem juntas em vez de uma esperar a outra terminar.
        return $this->db->query(
            "select id, banca, url, evento, nome_arquivo, status, pdf_status, tipo, objeto, deposito from (
               select id, banca, url, evento, nome_arquivo, status, pdf_status, tipo, objeto, deposito,
                      row_number() over (partition by banca order by
                        case tipo when 'prova_objetiva' then 0 when 'edital_abertura' then 1 when 'gabarito_definitivo' then 2 when 'gabarito' then 2
                                  when 'edital_retificacao' then 3 when 'gabarito_preliminar' then 4 when 'discursiva' then 5
                                  when 'padrao_resposta' then 6 else 7 end,
                        data_arquivo desc nulls last, id) as ordem
               from diztudo.acervo_arquivos
               where ((? and status = 'pendente' and tentativas < 3)
                  or (banca = any(string_to_array(?, ',')) and pdf_status = 'pendente' and pdf_tentativas < 3))
                 and (?::text is null or banca = any(string_to_array(?::text, ',')))
             ) f
             order by ordem, banca
             limit ?", [$comTexto, implode(',', $bancasComPdf), $soBanca, $soBanca, $n]);
    }

    /**
     * Vários PDFs guardados numa consulta só. @param list<array{id:string, objeto:string, bytes:int, sha256:string, deposito:int}> $l
     */
    public function gravarPdfs(array $l): void
    {
        if (!$l) return;
        $valores = [];
        $p = [];
        foreach ($l as $x) { $valores[] = '(?::bigint, ?, ?::bigint, ?, ?::int)'; array_push($p, $x['id'], $x['objeto'], $x['bytes'], $x['sha256'], $x['deposito']); }
        $this->db->execute(
            "update diztudo.acervo_arquivos a set pdf_status = 'guardado', objeto = v.objeto, bytes = v.bytes, sha256 = v.sha256, deposito = v.deposito,
               pdf_tentativas = a.pdf_tentativas + 1
             from (values " . implode(', ', $valores) . ") as v(id, objeto, bytes, sha256, deposito) where a.id = v.id", $p);
    }

    /**
     * Vários textos de uma vez: os que têm PDF guardado vão para o armazenamento em paralelo (o objeto do texto é o do PDF
     * com SUFIXO_TEXTO) e são marcados numa consulta só; os demais, e os que o armazenamento recusar, seguem por gravarTexto.
     * @param list<array{id:string, texto:string, paginas:int, bytes:int, sha256:string, banca:string, tipo:?string, objeto:?string, deposito:int}> $l
     */
    public function gravarTextos(array $l, int $simultaneos = 6): void
    {
        $porDeposito = [];
        $resto = [];
        foreach ($l as $x) {
            $s3 = ($x['objeto'] !== null && $this->vaiParaArmazenamento($x['tipo'])) ? $this->deposito($this->dono((string)$x['banca'], $x['objeto']), $x['deposito']) : null;
            if ($s3 === null || !method_exists($s3, 'guardarVarios')) { $resto[] = $x; continue; }
            $porDeposito[spl_object_id($s3)]['s3'] = $s3;
            $porDeposito[spl_object_id($s3)]['itens'][] = $x;
        }
        $ok = [];
        foreach ($porDeposito as ['s3' => $s3, 'itens' => $itens]) {
            $objetos = [];
            foreach ($itens as $x) $objetos[$x['objeto'] . self::SUFIXO_TEXTO] = [(string)gzencode($x['texto'], 9), 'application/gzip'];
            $res = $s3->guardarVarios($objetos, $simultaneos);
            foreach ($itens as $x) {
                if (($res[$x['objeto'] . self::SUFIXO_TEXTO] ?? null) === true) $ok[] = $x; else $resto[] = $x;
            }
        }
        if ($ok) {
            $valores = [];
            $p = [];
            foreach ($ok as $x) { $valores[] = '(?::bigint, ?::int, ?::bigint, ?)'; array_push($p, $x['id'], $x['paginas'], $x['bytes'], $x['sha256']); }
            $this->db->execute(
                "update diztudo.acervo_arquivos a set status = 'extraido', texto = null, texto_gz = null, texto_armazenado = true, paginas = v.paginas,
                   bytes = v.bytes, sha256 = v.sha256, erro = null, extraido_em = now(), tentativas = a.tentativas + 1
                 from (values " . implode(', ', $valores) . ") as v(id, paginas, bytes, sha256) where a.id = v.id", $p);
        }
        foreach ($resto as $x) $this->gravarTexto($x['id'], $x['texto'], $x['paginas'], $x['bytes'], $x['sha256']);
    }

    public function gravarTexto(string $id, string $texto, int $paginas, int $bytes, string $sha256): void
    {
        // com o PDF já guardado, o texto vai para o mesmo depósito; se o armazenamento falhar, fica no banco
        $l = $this->vaiParaArmazenamento(null) ? $this->db->one('select banca, tipo, objeto, deposito from diztudo.acervo_arquivos where id = ?', [$id]) : null;
        $s3 = ($l && $l['objeto'] !== null && $this->vaiParaArmazenamento($l['tipo'])) ? $this->deposito($this->dono((string)$l['banca'], $l['objeto']), (int)($l['deposito'] ?? 1)) : null;
        if ($s3 !== null) {
            try {
                $s3->guardar($l['objeto'] . self::SUFIXO_TEXTO, (string)gzencode($texto, 9), 'application/gzip');
                $this->db->execute(
                    "update diztudo.acervo_arquivos set status = 'extraido', texto = null, texto_gz = null, texto_armazenado = true, paginas = ?,
                       bytes = ?, sha256 = ?, erro = null, extraido_em = now(), tentativas = tentativas + 1 where id = ?",
                    [$paginas, $bytes, $sha256, $id]);
                return;
            } catch (\RuntimeException) {
                // segue para o banco
            }
        }
        $this->db->execute(
            "update diztudo.acervo_arquivos set status = 'extraido', texto = null, texto_gz = decode(?, 'base64'), paginas = ?, bytes = ?,
               sha256 = ?, erro = null, extraido_em = now(), tentativas = tentativas + 1 where id = ?",
            [self::compactar($texto), $paginas, $bytes, $sha256, $id]);
    }

    public function registrarFalha(string $id, string $erro): void
    {
        $this->db->execute(
            "update diztudo.acervo_arquivos set tentativas = tentativas + 1, erro = ?,
               status = case when tentativas + 1 >= 3 then 'falhou' else 'pendente' end where id = ? and status = 'pendente'",
            [mb_substr($erro, 0, 500), $id]);
    }

    /**
     * Mesmo arquivo já guardado em outro registro (o agregador repete o edital em cada prova do concurso):
     * aproveita PDF e texto sem baixar de novo. Devolve true se aproveitou.
     */
    public function reaproveitar(string $id, string $url): bool
    {
        return (bool)$this->db->one(
            "update diztudo.acervo_arquivos a set pdf_status = o.pdf_status, objeto = o.objeto, bytes = o.bytes, sha256 = o.sha256,
               status = case when a.status = 'pendente' and o.status = 'extraido' then 'extraido' else a.status end,
               texto = case when a.status = 'pendente' and o.status = 'extraido' then o.texto else a.texto end,
               texto_gz = case when a.status = 'pendente' and o.status = 'extraido' then o.texto_gz else a.texto_gz end,
               texto_armazenado = case when a.status = 'pendente' and o.status = 'extraido' then o.texto_armazenado else a.texto_armazenado end,
               deposito = o.deposito,
               paginas = coalesce(o.paginas, a.paginas), extraido_em = case when o.status = 'extraido' then now() else a.extraido_em end
             from (select * from diztudo.acervo_arquivos where url = ? and id <> ? and pdf_status = 'guardado' limit 1) o
             where a.id = ? returning a.id", [$url, $id, $id]);
    }

    public function gravarPdf(string $id, string $objeto, int $bytes, string $sha256, int $deposito = 1): void
    {
        $this->db->execute(
            "update diztudo.acervo_arquivos set pdf_status = 'guardado', objeto = ?, bytes = ?, sha256 = ?, deposito = ?,
               pdf_tentativas = pdf_tentativas + 1 where id = ?", [$objeto, $bytes, $sha256, $deposito, $id]);
    }

    /** Texto compactado (gzip) em base64, para gravar com decode(?, 'base64') sem depender de parâmetro binário. */
    public static function compactar(string $texto): string
    {
        return base64_encode((string)gzcompress($texto, 9));
    }

    public static function descompactar(?string $base64): ?string
    {
        if ($base64 === null || $base64 === '') return null;
        $t = @gzuncompress((string)base64_decode($base64, true));
        return $t === false ? null : $t;
    }

    /** Texto extraído de um arquivo (compactado ou, nos registros antigos ainda não convertidos, em texto puro). */
    public function texto(string $id): ?string
    {
        $l = $this->db->one("select banca, objeto, deposito, texto_armazenado, texto, encode(texto_gz, 'base64') as gz
            from diztudo.acervo_arquivos where id = ?", [$id]);
        if (!$l) return null;
        if (in_array($l['texto_armazenado'], [true, 't', 'true', '1'], true) && $l['objeto'] !== null) {
            // primeiro no armazenamento dono do PDF; textos gravados antes da correção podem estar no da banca do registro
            foreach (array_unique([$this->dono((string)$l['banca'], $l['objeto']), (string)$l['banca']]) as $b) {
                $s3 = $this->deposito($b, (int)($l['deposito'] ?? 1));
                try {
                    $t = $s3 ? @gzdecode($s3->ler($l['objeto'] . self::SUFIXO_TEXTO)) : false;
                    if (is_string($t)) return $t;
                } catch (\RuntimeException) {
                    // tenta o próximo; no fim, a cópia do banco, se ainda houver
                }
            }
        }
        return $l['gz'] !== null ? self::descompactar((string)$l['gz']) : ($l['texto'] ?? null);
    }

    /**
     * Leva para o armazenamento os textos que ainda estão no banco (só de arquivos com PDF guardado), conferindo cada um
     * (grava, lê de volta e compara) antes de marcar texto_armazenado. As cópias no banco ficam até a limpeza, que é
     * um passo separado. Textos iguais do mesmo PDF (o edital repetido em cada prova) sobem uma vez só.
     * @return array{migrados:int, falhas:int, restam:bool}
     */
    public function migrarTextos(?string $bancas, int $segundos, ?callable $log = null): array
    {
        $r = ['migrados' => 0, 'falhas' => 0, 'restam' => true];
        if ($this->depositos === null) return $r;
        $fim = time() + $segundos;
        $editais = $this->editaisNoArmazenamento ? '' : " and categoria <> 'edital'";
        $enviados = [];   // chave → sha256 do conteúdo já gravado nesta execução
        $ultimo = 0;
        while (time() < $fim) {
            $lote = $this->db->query(
                "select id, banca, objeto, deposito, texto, encode(texto_gz, 'base64') as gz from diztudo.acervo_arquivos
                  where not texto_armazenado and objeto is not null and (texto is not null or texto_gz is not null) and id > ?
                    and (?::text is null or banca = any(string_to_array(?::text, ','))) $editais
                  order by id limit 40", [$ultimo, $bancas, $bancas]);
            if (!$lote) { $r['restam'] = false; break; }
            // lote em paralelo: grava os textos de cada depósito de uma vez, lê de volta de uma vez, confere e marca numa consulta
            $porDeposito = [];
            foreach ($lote as $l) {
                $ultimo = max($ultimo, (int)$l['id']);
                $s3 = $this->deposito($this->dono((string)$l['banca'], $l['objeto'] ?? null), (int)($l['deposito'] ?? 1));
                $texto = $l['gz'] !== null ? self::descompactar((string)$l['gz']) : $l['texto'];
                if ($s3 === null || $texto === null || $texto === '') {
                    $r['falhas']++;
                    if ($log) $log("texto {$l['id']} não foi para o armazenamento: " . ($s3 === null ? 'depósito ' . ($l['deposito'] ?? 1) . ' da banca não configurado' : 'texto ilegível no banco'));
                    continue;
                }
                $chave = $l['objeto'] . self::SUFIXO_TEXTO;
                $porDeposito[spl_object_id($s3)]['s3'] = $s3;
                $porDeposito[spl_object_id($s3)]['itens'][$chave][] = ['id' => (int)$l['id'], 'hash' => hash('sha256', $texto), 'texto' => $texto];
            }
            $ok = [];
            foreach ($porDeposito as ['s3' => $s3, 'itens' => $itens]) {
                $novos = [];
                foreach ($itens as $chave => $ls) {
                    if (($enviados[$chave] ?? null) !== $ls[0]['hash']) $novos[$chave] = [(string)gzencode($ls[0]['texto'], 9), 'application/gzip'];
                }
                $gravados = $novos ? (method_exists($s3, 'guardarVarios') ? $s3->guardarVarios($novos) : self::umAUm($s3, $novos)) : [];
                $paraLer = array_keys(array_filter($gravados, fn($g) => $g === true));
                $lidos = [];
                if ($paraLer && method_exists($s3, 'lerVarios')) $lidos = $s3->lerVarios($paraLer);
                elseif ($paraLer) foreach ($paraLer as $o) { try { $lidos[$o] = $s3->ler($o); } catch (\Throwable $e) { $lidos[$o] = $e; } }
                foreach ($itens as $chave => $ls) {
                    $erro = null;
                    if (isset($novos[$chave])) {
                        $volta = is_string($lidos[$chave] ?? null) ? @gzdecode($lidos[$chave]) : null;
                        if (($gravados[$chave] ?? null) !== true) $erro = $gravados[$chave] instanceof \Throwable ? $gravados[$chave]->getMessage() : 'gravação falhou';
                        elseif (!is_string($volta) || hash('sha256', $volta) !== $ls[0]['hash']) $erro = 'conferência falhou: o texto lido de volta é diferente';
                        else $enviados[$chave] = $ls[0]['hash'];
                    }
                    foreach ($ls as $x) {
                        if ($erro === null && ($enviados[$chave] ?? null) === $x['hash']) { $ok[] = $x['id']; continue; }
                        $r['falhas']++;
                        if ($log) $log("texto {$x['id']} não foi para o armazenamento: " . ($erro ?? 'conteúdo diferente do já gravado'));
                    }
                }
            }
            if ($ok) {
                $this->db->execute('update diztudo.acervo_arquivos set texto_armazenado = true where id = any(?::bigint[]) and not texto_armazenado', ['{' . implode(',', $ok) . '}']);
                $r['migrados'] += count($ok);
            }
        }
        return $r;
    }

    /**
     * Limpeza das cópias no banco dos textos que já estão no armazenamento: lê cada texto no armazenamento (primeiro no
     * dono do PDF, depois no da banca do registro), compara o sha256 com a cópia do banco e só então zera texto e
     * texto_gz. Se o armazenamento não tiver o texto, ou tiver outro, desmarca texto_armazenado (a leitura volta a usar a
     * cópia do banco e a migração grava de novo); nada é apagado nesse caso. Sem $aplicar, só conta.
     * @return array{conferidos:int, limpos:int, ausentes:int, divergentes:int, sem_deposito:int, restam:bool}
     */
    public function limparTextos(int $segundos, bool $aplicar = true, ?callable $log = null): array
    {
        $r = ['conferidos' => 0, 'limpos' => 0, 'ausentes' => 0, 'divergentes' => 0, 'sem_deposito' => 0, 'restam' => true];
        if ($this->depositos === null) return $r;
        $fim = time() + $segundos;
        $ultimo = 0;
        while (time() < $fim) {
            $lote = $this->db->query(
                "select id, banca, objeto, deposito, texto, encode(texto_gz, 'base64') as gz from diztudo.acervo_arquivos
                  where texto_armazenado and objeto is not null and (texto is not null or texto_gz is not null) and id > ?
                  order by id limit 40", [$ultimo]);
            if (!$lote) { $r['restam'] = false; break; }
            // cada texto pode estar em até dois armazenamentos (o dono do PDF e o da banca do registro)
            $candidatos = [];   // id → lista de [chave do depósito, objeto]
            $pedidos = [];      // chave do depósito → ['s3' => cliente, 'objetos' => [...]]
            $esperado = [];
            foreach ($lote as $l) {
                $ultimo = max($ultimo, (int)$l['id']);
                $texto = $l['gz'] !== null ? self::descompactar((string)$l['gz']) : $l['texto'];
                $esperado[$l['id']] = $texto === null ? null : hash('sha256', $texto);
                $objeto = $l['objeto'] . self::SUFIXO_TEXTO;
                foreach (array_unique([$this->dono((string)$l['banca'], $l['objeto']), (string)$l['banca']]) as $b) {
                    $s3 = $this->deposito($b, (int)($l['deposito'] ?? 1));
                    if ($s3 === null) continue;
                    $k = (string)spl_object_id($s3);
                    $pedidos[$k]['s3'] = $s3;
                    $pedidos[$k]['objetos'][] = $objeto;
                    $candidatos[$l['id']][] = [$k, $objeto];
                }
            }
            $lidos = [];
            foreach ($pedidos as $k => ['s3' => $s3, 'objetos' => $objs]) {
                if (method_exists($s3, 'lerVarios')) $lidos[$k] = $s3->lerVarios($objs);
                else foreach (array_unique($objs) as $o) { try { $lidos[$k][$o] = $s3->ler($o); } catch (\Throwable $e) { $lidos[$k][$o] = $e; } }
            }
            $limpar = $desmarcar = [];
            foreach ($lote as $l) {
                $r['conferidos']++;
                if (empty($candidatos[$l['id']])) { $r['sem_deposito']++; continue; }   // depósito não configurado aqui: não mexe
                $achou = false;
                $igual = false;
                foreach ($candidatos[$l['id']] ?? [] as [$k, $o]) {
                    $c = $lidos[$k][$o] ?? null;
                    $t = is_string($c) ? @gzdecode($c) : false;
                    if (!is_string($t)) continue;
                    $achou = true;
                    if ($esperado[$l['id']] !== null && hash('sha256', $t) === $esperado[$l['id']]) { $igual = true; break; }
                }
                if ($igual) { $limpar[] = (int)$l['id']; continue; }
                $r[$achou ? 'divergentes' : 'ausentes']++;
                $desmarcar[] = (int)$l['id'];
                if ($log) $log("texto {$l['id']}: " . ($achou ? 'o armazenamento tem outro conteúdo' : 'não está no armazenamento') . '; a cópia do banco fica');
            }
            if ($aplicar && $limpar) {
                $this->db->execute('update diztudo.acervo_arquivos set texto = null, texto_gz = null where id = any(?::bigint[]) and texto_armazenado',
                    ['{' . implode(',', $limpar) . '}']);
            }
            if ($aplicar && $desmarcar) {
                $this->db->execute('update diztudo.acervo_arquivos set texto_armazenado = false where id = any(?::bigint[])',
                    ['{' . implode(',', $desmarcar) . '}']);
            }
            $r['limpos'] += count($limpar);
        }
        return $r;
    }

    /** @param array<string, array{0:string,1:string}> $objetos @return array<string, true|\Throwable> */
    private static function umAUm(object $s3, array $objetos): array
    {
        $r = [];
        foreach ($objetos as $o => [$c, $t]) { try { $s3->guardar($o, $c, $t); $r[$o] = true; } catch (\Throwable $e) { $r[$o] = $e; } }
        return $r;
    }

    /** Converte até $n textos antigos para o formato compactado. @return int quantos converteu */
    public function compactarAntigos(int $n): int
    {
        $feitos = 0;
        foreach ($this->db->query('select id, texto from diztudo.acervo_arquivos where texto is not null and texto_gz is null and not texto_armazenado limit ?', [$n]) as $l) {
            $this->db->execute("update diztudo.acervo_arquivos set texto_gz = decode(?, 'base64'), texto = null where id = ? and texto_gz is null",
                [self::compactar((string)$l['texto']), $l['id']]);
            $feitos++;
        }
        return $feitos;
    }

    public function falhaPdf(string $id, string $erro, bool $semEspaco = false): void
    {
        $this->db->execute(
            "update diztudo.acervo_arquivos set pdf_tentativas = pdf_tentativas + 1, erro = ?,
               pdf_status = case when ? then 'sem_espaco' when pdf_tentativas + 1 >= 3 then 'falhou' else 'pendente' end where id = ?",
            [mb_substr($erro, 0, 500), $semEspaco, $id]);
    }

    public function bytesGuardados(string $banca, int $deposito = 1): int
    {
        // cada objeto conta uma vez (o mesmo edital pode estar ligado a várias provas)
        return (int)($this->db->one("select coalesce(sum(b), 0) as b from (select distinct on (objeto) bytes as b from diztudo.acervo_arquivos
            where banca = ? and deposito = ? and pdf_status = 'guardado') x", [$banca, $deposito])['b'] ?? 0);
    }

    /** Armazenamentos cadastrados no banco (bancas ligadas sem editar o config.php). @return list<array<string,mixed>> */
    public function armazenamentosDoBanco(): array
    {
        try {
            return $this->db->query('select * from diztudo.acervo_armazenamentos order by banca, ordem');
        } catch (\Throwable) {
            return [];   // tabela ainda não criada
        }
    }

    public function resumo(): array
    {
        return [
            'eventos' => (int)($this->db->one('select count(*) as n from diztudo.acervo_eventos')['n'] ?? 0),
            'arquivos' => $this->db->query(
                'select banca, tipo, status, pdf_status, count(*) as n, coalesce(sum(coalesce(length(texto), octet_length(texto_gz) * 4)), 0) as caracteres, coalesce(sum(bytes), 0) as bytes
                 from diztudo.acervo_arquivos group by banca, tipo, status, pdf_status order by banca, tipo, status, pdf_status'),
        ];
    }
}
