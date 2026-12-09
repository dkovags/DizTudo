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

    /**
     * Grava o concurso e seus arquivos de uma vez. Arquivos novos entram nas filas conforme o tipo (PDF a guardar, texto a
     * extrair); arquivos já extraídos não mudam de descrição.
     */
    /** id numérico do evento na banca (cabe em integer), ou null */
    public static function idEvento(mixed $id): ?int
    {
        $t = trim((string)$id);
        return ($t !== '' && ctype_digit($t) && strlen($t) <= 9) ? (int)$t : null;
    }

    public function gravarEvento(array $evento, array $arquivos, string $banca = 'cebraspe'): void
    {
        $this->db->execute(
            "insert into diztudo.acervo_eventos (banca, codigo, id_evento, nome, nome_abreviado, ano, fase, cargos, atualizado_em)
             values (?, ?, ?, ?, ?, ?, ?, ?::jsonb, now())
             on conflict (banca, codigo) do update set id_evento = excluded.id_evento, nome = excluded.nome,
               nome_abreviado = excluded.nome_abreviado, ano = excluded.ano, fase = excluded.fase, cargos = excluded.cargos, atualizado_em = now()",
            // id_evento é inteiro no banco; o site da FCC usa ids com letras ("trt2r124"): esses ficam só no código do
            // evento ("portal-trt2r124"), e o id, nulo. Antes o insert falhava e o concurso não entrava (09/12/2026)
            [$banca, $evento['codigo'], self::idEvento($evento['id_evento'] ?? null), $evento['nome'], $evento['nome_abreviado'], $evento['ano'], $evento['fase'],
                Json::codificar($evento['cargos'])]);
        if (!$arquivos) return;
        $json = Json::codificar($arquivos);
        $this->db->execute(
            // status e pdf_status: colunas antigas, mantidas só até a limpeza (a sincronização das filas lê delas)
            "insert into diztudo.acervo_arquivos (banca, evento, nome_arquivo, descricao, tipo, data_arquivo, url, status, pdf_status)
             select ?, ?, a.nome_arquivo, a.descricao, a.tipo, a.data_arquivo::timestamptz, a.url, a.status, a.pdf_status
             from jsonb_to_recordset(?::jsonb) as a(nome_arquivo text, descricao text, tipo text, data_arquivo text, url text, status text, pdf_status text)
             on conflict (banca, evento, nome_arquivo) do update set descricao = excluded.descricao, tipo = excluded.tipo,
               data_arquivo = excluded.data_arquivo, url = excluded.url
             where not exists (select 1 from diztudo.fila_texto f where f.arquivo_id = diztudo.acervo_arquivos.id and f.situacao = 'extraido')",
            [$banca, $evento['codigo'], $json]);
        // filas dos arquivos que ainda não estão nelas (statusInicial decide: pendente entra, ignorado não)
        $this->db->execute(
            "insert into diztudo.fila_pdf (arquivo_id, situacao)
             select x.id, 'pendente' from diztudo.acervo_arquivos x
               join jsonb_to_recordset(?::jsonb) as a(nome_arquivo text, pdf_status text) on a.nome_arquivo = x.nome_arquivo
             where x.banca = ? and x.evento = ? and a.pdf_status = 'pendente' and x.documento_id is null
             on conflict (arquivo_id) do nothing", [$json, $banca, $evento['codigo']]);
        $this->db->execute(
            "insert into diztudo.fila_texto (arquivo_id, situacao)
             select x.id, 'pendente' from diztudo.acervo_arquivos x
               join jsonb_to_recordset(?::jsonb) as a(nome_arquivo text, status text) on a.nome_arquivo = x.nome_arquivo
             where x.banca = ? and x.evento = ? and a.status = 'pendente'
             on conflict (arquivo_id) do nothing", [$json, $banca, $evento['codigo']]);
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

    /** Nomes dos eventos do site oficial gravados nas últimas horas (para sites em que o id da lista muda a cada leitura). @return array<string, true> */
    public function nomesAtualizadosDesde(int $horas, string $banca): array
    {
        $r = [];
        foreach ($this->db->query("select nome from diztudo.acervo_eventos where banca = ? and codigo like 'portal-%' and atualizado_em > now() - (? || ' hours')::interval", [$banca, (string)$horas]) as $l) $r[(string)$l['nome']] = true;
        return $r;
    }

    public function atualizadosDesde(int $horas, string $banca = 'cebraspe'): array
    {
        $r = [];
        foreach ($this->db->query("select codigo from diztudo.acervo_eventos where banca = ? and atualizado_em > now() - (? || ' hours')::interval", [$banca, (string)$horas]) as $l) $r[$l['codigo']] = true;
        return $r;
    }

    /**
     * Fila: arquivos com texto a extrair ou PDF a guardar. Provas objetivas e gabaritos primeiro, mais recentes antes, com
     * revezamento entre bancas (1º de cada, 2º de cada...). $soBanca: uma banca ou várias separadas por vírgula.
     * @param list<string> $bancasComPdf bancas com armazenamento configurado
     * @return list<array{id:string,banca:string,url:string,evento:string,nome_arquivo:string,status:string,pdf_status:string,tipo:?string,objeto:?string,deposito:?string}>
     */
    public function pendentes(int $n, array $bancasComPdf, bool $comTexto = true, ?string $soBanca = null): array
    {
        return $this->db->query(
            "select * from (
               select a.id, a.banca, a.url, a.evento, a.nome_arquivo, a.tipo, d.objeto, d.deposito, d.banca as documento_banca,
                      coalesce(t.situacao, 'ignorado') as status,
                      case when d.id is not null then 'guardado' else coalesce(p.situacao, 'ignorado') end as pdf_status,
                      row_number() over (partition by a.banca order by
                        case a.tipo when 'prova_objetiva' then 0 when 'edital_abertura' then 1 when 'gabarito_definitivo' then 2 when 'gabarito' then 2
                                    when 'edital_retificacao' then 3 when 'gabarito_preliminar' then 4 when 'discursiva' then 5
                                    when 'padrao_resposta' then 6 else 7 end,
                        a.data_arquivo desc nulls last, a.id) as ordem
               from diztudo.acervo_arquivos a
               left join diztudo.fila_texto t on t.arquivo_id = a.id
               left join diztudo.fila_pdf p on p.arquivo_id = a.id
               left join diztudo.documentos d on d.id = a.documento_id
               where ((? and t.situacao = 'pendente' and t.tentativas < 3)
                  or (a.banca = any(string_to_array(?, ',')) and p.situacao = 'pendente' and p.tentativas < 3 and a.documento_id is null))
                 and (?::text is null or a.banca = any(string_to_array(?::text, ',')))
             ) f
             order by ordem, banca
             limit ?", [$comTexto, implode(',', $bancasComPdf), $soBanca, $soBanca, $n]);
    }

    /**
     * PDFs guardados: cria o documento (um por sha256) e liga o arquivo a ele, numa consulta só.
     * @param list<array{id:string, objeto:string, bytes:int, sha256:string, deposito:int, banca?:string}> $l
     */
    public function gravarPdfs(array $l): void
    {
        if (!$l) return;
        $v = []; $p = [];
        foreach ($l as $x) { $v[] = '(?::bigint, ?, ?, ?::smallint, ?, ?::bigint)'; array_push($p, $x['id'], $x['sha256'], $x['banca'] ?? null, $x['deposito'], $x['objeto'], $x['bytes']); }
        $valores = implode(', ', $v);
        $this->db->execute(
            "with v(id, sha256, banca, deposito, objeto, bytes) as (values $valores),
             novos as (
               insert into diztudo.documentos (sha256, banca, deposito, objeto, bytes)
               select distinct on (v.sha256) v.sha256, coalesce(v.banca, a.banca), v.deposito, v.objeto, v.bytes
                 from v join diztudo.acervo_arquivos a on a.id = v.id
               on conflict (sha256) do nothing returning id, sha256),
             docs as (select id, sha256 from novos union all select d.id, d.sha256 from diztudo.documentos d join v on v.sha256 = d.sha256),
             liga as (update diztudo.acervo_arquivos a set documento_id = (select min(id) from docs where docs.sha256 = v.sha256)
                        from v where a.id = v.id returning a.id)
             insert into diztudo.fila_pdf (arquivo_id, situacao, tentativas)
             select id, 'guardado', 1 from liga
             on conflict (arquivo_id) do update set situacao = 'guardado', tentativas = diztudo.fila_pdf.tentativas + 1, erro = null, atualizado_em = now()",
            $p);
    }

    /** Documentos já guardados com estes sha256 (o mesmo PDF publicado em outro concurso ou banca). @param list<string> $shas @return array<string, array{id:string, objeto:string, deposito:string, banca:string}> */
    public function documentosPorSha(array $shas): array
    {
        if (!$shas) return [];
        $r = [];
        foreach ($this->db->query('select id, sha256, objeto, deposito, banca, texto_armazenado from diztudo.documentos where sha256 = any(?::text[])',
            ['{' . implode(',', array_unique($shas)) . '}']) as $l) $r[$l['sha256']] = $l;
        return $r;
    }

    /** Liga arquivos a documentos já guardados. @param array<string, string> $ligacoes id do arquivo => id do documento */
    public function ligarDocumentos(array $ligacoes): void
    {
        if (!$ligacoes) return;
        $v = []; $p = [];
        foreach ($ligacoes as $arq => $doc) { $v[] = '(?::bigint, ?::bigint)'; array_push($p, (string)$arq, (string)$doc); }
        $this->db->execute("with v(arq, doc) as (values " . implode(', ', $v) . "),
             liga as (update diztudo.acervo_arquivos a set documento_id = v.doc from v where a.id = v.arq returning a.id)
             insert into diztudo.fila_pdf (arquivo_id, situacao, tentativas) select id, 'guardado', 1 from liga
             on conflict (arquivo_id) do update set situacao = 'guardado', erro = null, atualizado_em = now()", $p);
    }

    /** Arquivos cujo documento já tem o texto no armazenamento: dá o texto por extraído. @param list<string> $ids */
    public function textosJaExtraidos(array $ids): void
    {
        if (!$ids) return;
        $this->db->execute("update diztudo.fila_texto set situacao = 'extraido', extraido_em = now(), erro = null, atualizado_em = now()
            where arquivo_id = any(?::bigint[]) and situacao = 'pendente'", ['{' . implode(',', $ids) . '}']);
    }

    /**
     * Vários textos de uma vez: os que têm documento vão para o armazenamento em paralelo (objeto do documento + SUFIXO_TEXTO)
     * e são marcados numa consulta só; os demais, e os que o armazenamento recusar, seguem por gravarTexto.
     * @param list<array{id:string, texto:string, paginas:int, bytes:int, sha256:string, banca:string, tipo:?string, objeto:?string, deposito:int, documento_banca?:string}> $l
     */
    public function gravarTextos(array $l, int $simultaneos = 6): void
    {
        $porDeposito = [];
        $resto = [];
        foreach ($l as $x) {
            $s3 = ($x['objeto'] !== null && $this->vaiParaArmazenamento($x['tipo'])) ? $this->deposito($x['documento_banca'] ?? $x['banca'], $x['deposito']) : null;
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
            $v = []; $p = [];
            foreach ($ok as $x) { $v[] = '(?::bigint, ?::int)'; array_push($p, $x['id'], $x['paginas']); }
            $this->db->execute(
                "with v(id, paginas) as (values " . implode(', ', $v) . "),
                 d as (update diztudo.documentos d set texto_armazenado = true, paginas = v.paginas
                         from v join diztudo.acervo_arquivos a on a.id = v.id where d.id = a.documento_id returning d.id)
                 insert into diztudo.fila_texto (arquivo_id, situacao, tentativas, extraido_em)
                 select id, 'extraido', 1, now() from v
                 on conflict (arquivo_id) do update set situacao = 'extraido', tentativas = diztudo.fila_texto.tentativas + 1, erro = null,
                   extraido_em = now(), atualizado_em = now()", $p);
        }
        foreach ($resto as $x) $this->gravarTexto($x['id'], $x['texto'], $x['paginas'], $x['bytes'], $x['sha256']);
    }

    public function gravarTexto(string $id, string $texto, int $paginas, int $bytes, string $sha256): void
    {
        // com o PDF guardado, o texto vai para o armazenamento, ao lado dele; se não houver documento ou o armazenamento
        // falhar, fica compactado no banco (coluna texto_gz do arquivo)
        $l = $this->db->one('select a.tipo, d.id as documento, d.banca, d.objeto, d.deposito from diztudo.acervo_arquivos a
            left join diztudo.documentos d on d.id = a.documento_id where a.id = ?', [$id]);
        $s3 = ($l && $l['objeto'] !== null && $this->vaiParaArmazenamento($l['tipo'])) ? $this->deposito((string)$l['banca'], (int)($l['deposito'] ?? 1)) : null;
        $noArmazenamento = false;
        if ($s3 !== null) {
            try {
                $s3->guardar($l['objeto'] . self::SUFIXO_TEXTO, (string)gzencode($texto, 9), 'application/gzip');
                $this->db->execute('update diztudo.documentos set texto_armazenado = true, paginas = ? where id = ?', [$paginas, $l['documento']]);
                $noArmazenamento = true;
            } catch (\RuntimeException) {
                // segue para o banco
            }
        }
        if (!$noArmazenamento) {
            $this->db->execute("update diztudo.acervo_arquivos set texto = null, texto_gz = decode(?, 'base64') where id = ?", [self::compactar($texto), $id]);
        }
        $this->db->execute(
            "insert into diztudo.fila_texto (arquivo_id, situacao, tentativas, extraido_em) values (?, 'extraido', 1, now())
             on conflict (arquivo_id) do update set situacao = 'extraido', tentativas = diztudo.fila_texto.tentativas + 1, erro = null,
               extraido_em = now(), atualizado_em = now()", [$id]);
    }

    public function registrarFalha(string $id, string $erro): void
    {
        $this->db->execute(
            "update diztudo.fila_texto set tentativas = tentativas + 1, erro = ?, atualizado_em = now(),
               situacao = case when tentativas + 1 >= 3 then 'falhou' else 'pendente' end where arquivo_id = ? and situacao = 'pendente'",
            [mb_substr($erro, 0, 500), $id]);
    }

    /**
     * Mesmo endereço já guardado em outro registro (o agregador repete o edital em cada prova do concurso): liga o arquivo
     * ao documento, sem baixar de novo, e dá o texto por extraído se o documento já o tem. Devolve true se aproveitou.
     */
    public function reaproveitar(string $id, string $url): bool
    {
        $o = $this->db->one("select d.id, d.texto_armazenado or exists (select 1 from diztudo.acervo_arquivos x join diztudo.fila_texto t on t.arquivo_id = x.id
                where x.documento_id = d.id and t.situacao = 'extraido') as com_texto
            from diztudo.acervo_arquivos a join diztudo.documentos d on d.id = a.documento_id where a.url = ? and a.id <> ? limit 1", [$url, $id]);
        if (!$o) return false;
        $this->ligarDocumentos([$id => (string)$o['id']]);
        if (in_array($o['com_texto'], [true, 't', 'true', '1'], true)) {
            $this->db->execute("update diztudo.fila_texto set situacao = 'extraido', extraido_em = now(), erro = null, atualizado_em = now()
                where arquivo_id = ? and situacao = 'pendente'", [$id]);
        }
        return true;
    }

    public function gravarPdf(string $id, string $objeto, int $bytes, string $sha256, int $deposito = 1): void
    {
        $this->gravarPdfs([['id' => $id, 'objeto' => $objeto, 'bytes' => $bytes, 'sha256' => $sha256, 'deposito' => $deposito]]);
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

    /** Texto extraído de um arquivo: do armazenamento (pelo documento) ou, na falta, da cópia compactada no banco. */
    /** @var array{0:string, 1:?string}|null último pacote lido (as partes de um pacote são separadas em sequência) */
    private ?array $pacoteLido = null;

    /**
     * Cria um arquivo do acervo para cada PDF de dentro de um pacote ZIP (migração 043), com o texto já disponível pelo
     * pacote: provas como prova_objetiva e gabaritos pelo nome. Repetir não duplica. @param list<array{ordem:int, nome:string}> $partes
     * @return int partes criadas
     */
    public function criarPartes(array $pacote, array $partes): int
    {
        $n = 0;
        foreach ($partes as $p) {
            $nome = basename((string)$p['nome']);
            $dobrado = \DizTudo\Domain\RegrasQuestoes::dobrarTexto($nome);
            $tipo = str_contains($dobrado, 'gabarito') ? (str_contains($dobrado, 'definitiv') ? 'gabarito_definitivo' : 'gabarito_preliminar') : 'prova_objetiva';
            $descricao = trim((string)($pacote['descricao'] ?? '')) . ' – ' . preg_replace('/\.pdf$/i', '', $nome);
            $l = $this->db->one("insert into diztudo.acervo_arquivos (banca, evento, nome_arquivo, descricao, tipo, url, status, pdf_status, pacote_id, pacote_ordem, data_arquivo)
                select banca, evento, nome_arquivo || '#' || lpad(?::text, 2, '0') || ' ' || ?, ?, ?, coalesce(url, '') || '#parte-' || ?::text, 'extraido', 'pacote', id, ?::smallint, data_arquivo
                  from diztudo.acervo_arquivos where id = ?
                on conflict do nothing returning id", [(string)$p['ordem'], mb_substr($nome, 0, 200), mb_substr($descricao, 0, 500), $tipo, (string)$p['ordem'], (int)$p['ordem'], (string)$pacote['id']]);
            if (!$l) continue;
            $this->db->execute("insert into diztudo.fila_texto (arquivo_id, situacao, tentativas, extraido_em) values (?, 'extraido', 1, now())
                on conflict (arquivo_id) do update set situacao = 'extraido', erro = null, atualizado_em = now()", [(string)$l['id']]);
            $n++;
        }
        return $n;
    }

    public function texto(string $id): ?string
    {
        $sql = "select d.banca, a.banca as banca_registro, d.objeto, d.deposito, d.texto_armazenado, a.texto, encode(a.texto_gz, 'base64') as gz%s
            from diztudo.acervo_arquivos a left join diztudo.documentos d on d.id = a.documento_id where a.id = ?";
        try {
            $l = $this->db->one(sprintf($sql, ', a.pacote_id, a.pacote_ordem'), [$id]);
        } catch (\DizTudo\Infra\Db\ErroBanco $e) {
            if ($e->sqlstate !== '42703') throw $e;
            $l = $this->db->one(sprintf($sql, ''), [$id]);   // migração 043 ainda não aplicada
        }
        if (!$l) return null;
        // parte de pacote ZIP (migração 043): o texto é o trecho do pacote com a ordem da parte
        if (($l['pacote_id'] ?? null) !== null) {
            $pid = (string)$l['pacote_id'];
            if (($this->pacoteLido[0] ?? null) !== $pid) $this->pacoteLido = [$pid, $this->texto($pid)];
            if ($this->pacoteLido[1] === null) return null;
            try {
                foreach (\DizTudo\Domain\RegrasPacotes::desmembrar($this->pacoteLido[1]) as $p) {
                    if ($p['ordem'] === (int)$l['pacote_ordem']) return $p['texto'] !== '' ? $p['texto'] : null;
                }
            } catch (\InvalidArgumentException) {
            }
            return null;
        }
        if (in_array($l['texto_armazenado'], [true, 't', 'true', '1'], true) && $l['objeto'] !== null) {
            // primeiro no armazenamento do documento; textos gravados antes da correção do dono podem estar no da banca do registro
            foreach (array_unique([$this->dono((string)$l['banca'], $l['objeto']), (string)$l['banca'], (string)($l['banca_registro'] ?? $l['banca'])]) as $b) {
                $s3 = $this->deposito($b, (int)($l['deposito'] ?? 1));
                try {
                    $t = $s3 ? @gzdecode($s3->ler($l['objeto'] . self::SUFIXO_TEXTO)) : false;
                    if (is_string($t)) return $t;
                } catch (\RuntimeException) {
                    // tenta o próximo; no fim, a cópia do banco, se ainda houver
                }
            }
        }
        if ($l['gz'] !== null || $l['texto'] !== null) return $l['gz'] !== null ? self::descompactar((string)$l['gz']) : $l['texto'];
        // outro arquivo do mesmo documento com a cópia no banco (o edital repetido, aproveitado antes de o texto ir para o armazenamento)
        $o = $this->db->one("select x.texto, encode(x.texto_gz, 'base64') as gz from diztudo.acervo_arquivos a join diztudo.acervo_arquivos x on x.documento_id = a.documento_id
            where a.id = ? and a.documento_id is not null and (x.texto is not null or x.texto_gz is not null) limit 1", [$id]);
        return $o ? ($o['gz'] !== null ? self::descompactar((string)$o['gz']) : $o['texto']) : null;
    }

    /**
     * Leva para o armazenamento os textos que ainda estão no banco (só de arquivos com documento), conferindo cada um
     * (grava, lê de volta e compara) antes de marcar o documento (texto_armazenado). As cópias no banco ficam até a limpeza, que é
     * um passo separado. Textos iguais do mesmo PDF (o edital repetido em cada prova) sobem uma vez só.
     * @return array{migrados:int, falhas:int, restam:bool}
     */
    public function migrarTextos(?string $bancas, int $segundos, ?callable $log = null): array
    {
        $r = ['migrados' => 0, 'falhas' => 0, 'restam' => true];
        if ($this->depositos === null) return $r;
        $fim = time() + $segundos;
        $editais = $this->editaisNoArmazenamento ? '' : " and a.categoria <> 'edital'";
        $enviados = [];   // chave → sha256 do conteúdo já gravado nesta execução
        $ultimo = 0;
        while (time() < $fim) {
            $lote = $this->db->query(
                "select a.id, d.id as documento, d.banca, d.objeto, d.deposito, a.texto, encode(a.texto_gz, 'base64') as gz
                   from diztudo.acervo_arquivos a join diztudo.documentos d on d.id = a.documento_id
                  where not d.texto_armazenado and (a.texto is not null or a.texto_gz is not null) and a.id > ?
                    and (?::text is null or a.banca = any(string_to_array(?::text, ','))) $editais
                  order by a.id limit 40", [$ultimo, $bancas, $bancas]);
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
                $porDeposito[spl_object_id($s3)]['itens'][$chave][] = ['id' => (int)$l['documento'], 'hash' => hash('sha256', $texto), 'texto' => $texto];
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
                $ok = array_values(array_unique($ok));
                $this->db->execute('update diztudo.documentos set texto_armazenado = true where id = any(?::bigint[]) and not texto_armazenado', ['{' . implode(',', $ok) . '}']);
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
                "select a.id, a.documento_id, d.banca, a.banca as banca_registro, d.objeto, d.deposito, a.texto, encode(a.texto_gz, 'base64') as gz
                   from diztudo.acervo_arquivos a join diztudo.documentos d on d.id = a.documento_id
                  where d.texto_armazenado and (a.texto is not null or a.texto_gz is not null) and a.id > ?
                  order by a.id limit 40", [$ultimo]);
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
                foreach (array_unique([$this->dono((string)$l['banca'], $l['objeto']), (string)$l['banca'], (string)($l['banca_registro'] ?? $l['banca'])]) as $b) {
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
                $desmarcar[] = (int)$l['documento_id'];
                if ($log) $log("texto {$l['id']}: " . ($achou ? 'o armazenamento tem outro conteúdo' : 'não está no armazenamento') . '; a cópia do banco fica');
            }
            if ($aplicar && $limpar) {
                $this->db->execute('update diztudo.acervo_arquivos set texto = null, texto_gz = null where id = any(?::bigint[])',
                    ['{' . implode(',', $limpar) . '}']);
            }
            if ($aplicar && $desmarcar) {
                $this->db->execute('update diztudo.documentos set texto_armazenado = false where id = any(?::bigint[])',
                    ['{' . implode(',', array_unique($desmarcar)) . '}']);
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


    public function falhaPdf(string $id, string $erro, bool $semEspaco = false): void
    {
        $this->db->execute(
            "insert into diztudo.fila_pdf (arquivo_id, situacao, tentativas, erro) values (?, case when ? then 'sem_espaco' else 'pendente' end, 1, ?)
             on conflict (arquivo_id) do update set tentativas = diztudo.fila_pdf.tentativas + 1, erro = excluded.erro, atualizado_em = now(),
               situacao = case when ? then 'sem_espaco' when diztudo.fila_pdf.tentativas + 1 >= 3 then 'falhou' else 'pendente' end",
            [$id, $semEspaco, mb_substr($erro, 0, 500), $semEspaco]);
    }

    public function bytesGuardados(string $banca, int $deposito = 1): int
    {
        return (int)($this->db->one('select coalesce(sum(bytes), 0) as b from diztudo.documentos where banca = ? and deposito = ?', [$banca, $deposito])['b'] ?? 0);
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
                "select a.banca, a.tipo, coalesce(t.situacao, 'ignorado') as status, case when a.documento_id is not null then 'guardado' else coalesce(p.situacao, 'ignorado') end as pdf_status,
                        count(*) as n, coalesce(sum(d.bytes), 0) as bytes
                 from diztudo.acervo_arquivos a left join diztudo.fila_texto t on t.arquivo_id = a.id left join diztudo.fila_pdf p on p.arquivo_id = a.id
                 left join diztudo.documentos d on d.id = a.documento_id
                 group by 1, 2, 3, 4 order by 1, 2, 3, 4"),
        ];
    }
}
