<?php
declare(strict_types=1);

namespace DizTudo\Repository;

use DizTudo\Infra\Db\Database;
use DizTudo\Infra\Db\Json;

final class AcervoRepository
{
    public function __construct(private readonly Database $db)
    {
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
            "select id, banca, url, evento, nome_arquivo, status, pdf_status from (
               select id, banca, url, evento, nome_arquivo, status, pdf_status,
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

    public function gravarTexto(string $id, string $texto, int $paginas, int $bytes, string $sha256): void
    {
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
        $l = $this->db->one("select texto, encode(texto_gz, 'base64') as gz from diztudo.acervo_arquivos where id = ?", [$id]);
        if (!$l) return null;
        return $l['gz'] !== null ? self::descompactar((string)$l['gz']) : ($l['texto'] ?? null);
    }

    /** Converte até $n textos antigos para o formato compactado. @return int quantos converteu */
    public function compactarAntigos(int $n): int
    {
        $feitos = 0;
        foreach ($this->db->query('select id, texto from diztudo.acervo_arquivos where texto is not null and texto_gz is null limit ?', [$n]) as $l) {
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
            return $this->db->query('select banca, ordem, endpoint, regiao, bucket, chave, segredo, disparar from diztudo.acervo_armazenamentos order by banca, ordem');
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
