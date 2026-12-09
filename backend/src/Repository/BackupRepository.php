<?php
declare(strict_types=1);

namespace DizTudo\Repository;

use DizTudo\Infra\Db\Database;

/** O que já foi copiado para cada destino de backup (diztudo.acervo_backups). */
final class BackupRepository
{
    public const TENTATIVAS = 3;

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * PDFs guardados ainda sem cópia no destino (ou com falha e menos de 3 tentativas), por banca e id.
     * "repetido": outro concurso da mesma banca tem o mesmo ano e nome (a pasta leva o código do concurso).
     * @param list<string> $bancas só as bancas cujo armazenamento está configurado
     * @return list<array<string, ?string>>
     */
    public function pendentes(string $destino, int $n, array $bancas): array
    {
        if (!$bancas) return [];
        $marcas = implode(',', array_fill(0, count($bancas), '?'));
        return $this->db->query(
            "with ev as (
                select banca, codigo, ano, nome, organizadora,
                       count(*) over (partition by banca, ano, lower(coalesce(nome, codigo))) > 1 as repetido
                  from diztudo.acervo_eventos
             )
             select a.id, a.banca, d.banca as banca_deposito, a.tipo, a.evento, a.nome_arquivo, d.objeto, d.deposito, d.bytes, ev.ano, ev.nome, ev.repetido, ev.organizadora
               from diztudo.acervo_arquivos a
               join diztudo.documentos d on d.id = a.documento_id
               join ev on ev.banca = a.banca and ev.codigo = a.evento
               left join diztudo.acervo_backups b on b.arquivo_id = a.id and b.destino = ?
              where d.banca in ($marcas)
                and (b.arquivo_id is null or (b.situacao = 'falha' and b.tentativas < " . self::TENTATIVAS . "))
              order by a.banca, a.id
              limit " . max(1, $n),
            array_merge([$destino], $bancas)
        );
    }

    /**
     * Cópias feitas antes das subpastas Provas/Gabaritos/Outros (só arquivos que não são editais e estão direto na pasta
     * do concurso), para mover para o lugar da regra atual.
     * @return list<array<string, ?string>>
     */
    public function foraDaRegra(string $destino, int $n): array
    {
        return $this->db->query(
            "with ev as (
                select banca, codigo, ano, nome,
                       count(*) over (partition by banca, ano, lower(coalesce(nome, codigo))) > 1 as repetido
                  from diztudo.acervo_eventos
             )
             select a.id, a.banca, a.tipo, a.evento, a.nome_arquivo, d.objeto, ev.ano, ev.nome, ev.repetido, b.caminho
               from diztudo.acervo_backups b
               join diztudo.acervo_arquivos a on a.id = b.arquivo_id
               left join diztudo.documentos d on d.id = a.documento_id
               join ev on ev.banca = a.banca and ev.codigo = a.evento
              where b.destino = ? and b.situacao = 'ok' and a.categoria <> 'edital'
                and b.caminho !~ '/(Provas|Gabaritos|Outros)/[^/]+$'
              order by a.id limit " . max(1, $n),
            [$destino]
        );
    }

    /** Cópias de concursos com organizadora diferente da banca do acervo (para irem à pasta da organizadora). */
    public function comOrganizadora(string $destino): array
    {
        return $this->db->query(
            "with ev as (
                select banca, codigo, ano, nome, organizadora,
                       count(*) over (partition by banca, ano, lower(coalesce(nome, codigo))) > 1 as repetido
                  from diztudo.acervo_eventos
             )
             select a.id, a.banca, a.tipo, a.evento, a.nome_arquivo, d.objeto, ev.ano, ev.nome, ev.repetido, ev.organizadora, b.caminho
               from diztudo.acervo_backups b
               join diztudo.acervo_arquivos a on a.id = b.arquivo_id
               left join diztudo.documentos d on d.id = a.documento_id
               join ev on ev.banca = a.banca and ev.codigo = a.evento
              where b.destino = ? and b.situacao = 'ok' and ev.organizadora is not null and ev.organizadora <> a.banca
              order by a.id",
            [$destino]
        );
    }

    public function atualizarCaminho(string $arquivoId, string $destino, string $caminho): void
    {
        $this->db->execute('update diztudo.acervo_backups set caminho = ? where arquivo_id = ? and destino = ?', [$caminho, $arquivoId, $destino]);
    }

    /** Esquece a cópia (o arquivo volta para a fila de envio). */
    public function esquecer(string $arquivoId, string $destino): void
    {
        $this->db->execute('delete from diztudo.acervo_backups where arquivo_id = ? and destino = ?', [$arquivoId, $destino]);
    }

    /** Outro arquivo já usa este caminho no destino? */
    public function caminhoOcupado(string $destino, string $caminho, string $arquivoId): bool
    {
        return $this->db->one('select 1 as x from diztudo.acervo_backups where destino = ? and lower(caminho) = lower(?) and arquivo_id <> ?',
            [$destino, $caminho, $arquivoId]) !== null;
    }

    /**
     * Caminhos do lote já usados por outros arquivos no destino (uma consulta para o lote inteiro).
     * @param array<string, string> $caminhos id do arquivo => caminho
     * @return array<string, true> ids cujo caminho está ocupado
     */
    public function caminhosOcupados(string $destino, array $caminhos): array
    {
        if (!$caminhos) return [];
        $json = json_encode(array_map(fn($id, $c) => ['i' => (string)$id, 'c' => $c], array_keys($caminhos), $caminhos), JSON_UNESCAPED_UNICODE);
        $r = [];
        foreach ($this->db->query("select x.i from jsonb_to_recordset(?::jsonb) as x(i bigint, c text)
            where exists (select 1 from diztudo.acervo_backups b where b.destino = ? and lower(b.caminho) = lower(x.c) and b.arquivo_id <> x.i)",
            [$json, $destino]) as $l) $r[(string)$l['i']] = true;
        return $r;
    }

    /** Registra vários envios de uma vez. @param list<array{0:string,1:string,2:int,3?:string,4?:bool}> $envios [id, caminho, bytes, md5, travado] */
    public function registrarEnvios(string $destino, array $envios): void
    {
        foreach (array_chunk($envios, 100) as $lote) {
            $valores = [];
            $params = [];
            foreach ($lote as $e) {
                [$id, $caminho, $bytes] = $e;
                $valores[] = "(?, ?, ?, 'ok', ?, ?, ?::boolean, now())";
                array_push($params, $id, $destino, $caminho, $bytes, $e[3] ?? null, !empty($e[4]) ? 'true' : 'false');
            }
            $this->db->execute('insert into diztudo.acervo_backups (arquivo_id, destino, caminho, situacao, bytes, md5, bloqueado, conferido_em) values ' . implode(', ', $valores) . "
                on conflict (arquivo_id, destino) do update
                set caminho = excluded.caminho, situacao = 'ok', bytes = excluded.bytes, md5 = excluded.md5, bloqueado = excluded.bloqueado,
                    conferido_em = excluded.conferido_em, erro = null, tentativas = 0, enviado_em = now()", $params);
        }
    }

    /**
     * Cópias registradas como feitas no destino, para a conferência.
     * @return list<array{arquivo_id:string, caminho:string, bytes:?string, md5:?string, bloqueado:bool|string, objeto:?string, deposito:?string, banca:string, banca_deposito:?string}>
     */
    public function copiasFeitas(string $destino): array
    {
        return $this->db->query("select b.arquivo_id, b.caminho, b.bytes, b.md5, b.bloqueado, d.objeto, d.deposito, a.banca, d.banca as banca_deposito
              from diztudo.acervo_backups b
              join diztudo.acervo_arquivos a on a.id = b.arquivo_id
              left join diztudo.documentos d on d.id = a.documento_id
             where b.destino = ? and b.situacao = 'ok'", [$destino]);
    }

    /** Devolve à fila (recópia) as cópias que faltam ou mudaram no destino. @param array<string, string> $motivos arquivo_id => motivo */
    public function recopiar(string $destino, array $motivos): void
    {
        foreach (array_chunk($motivos, 500, true) as $lote) {
            $json = json_encode(array_map(fn($id, $m) => ['i' => (string)$id, 'm' => $m], array_keys($lote), $lote), JSON_UNESCAPED_UNICODE);
            $this->db->execute("update diztudo.acervo_backups b set situacao = 'falha', tentativas = 0, erro = 'conferência: ' || x.m, bloqueado = false
                  from jsonb_to_recordset(?::jsonb) as x(i bigint, m text) where b.destino = ? and b.arquivo_id = x.i", [$json, $destino]);
        }
    }

    /**
     * Grava o resultado da conferência das cópias íntegras: MD5 (quando veio do original), trava e data.
     * @param array<string, array{md5?:?string, bloqueado?:bool}> $dados arquivo_id => campos
     */
    public function conferidas(string $destino, array $dados): void
    {
        foreach (array_chunk($dados, 500, true) as $lote) {
            $json = json_encode(array_map(fn($id, $d) => ['i' => (string)$id, 'm' => $d['md5'] ?? null, 'b' => $d['bloqueado'] ?? null], array_keys($lote), $lote));
            $this->db->execute("update diztudo.acervo_backups b set md5 = coalesce(x.m, b.md5), bloqueado = coalesce(x.b, b.bloqueado), conferido_em = now()
                  from jsonb_to_recordset(?::jsonb) as x(i bigint, m text, b boolean) where b.destino = ? and b.arquivo_id = x.i", [$json, $destino]);
        }
    }

    public function registrarEnvio(string $arquivoId, string $destino, string $caminho, int $bytes): void
    {
        $this->db->execute(
            "insert into diztudo.acervo_backups (arquivo_id, destino, caminho, situacao, bytes) values (?, ?, ?, 'ok', ?)
             on conflict (arquivo_id, destino) do update
                set caminho = excluded.caminho, situacao = 'ok', bytes = excluded.bytes, erro = null, enviado_em = now()",
            [$arquivoId, $destino, $caminho, $bytes]
        );
    }

    public function registrarFalha(string $arquivoId, string $destino, string $caminho, string $erro): void
    {
        $this->db->execute(
            "insert into diztudo.acervo_backups (arquivo_id, destino, caminho, situacao, erro) values (?, ?, ?, 'falha', ?)
             on conflict (arquivo_id, destino) do update
                set situacao = 'falha', tentativas = diztudo.acervo_backups.tentativas + 1, erro = excluded.erro, enviado_em = now()",
            [$arquivoId, $destino, $caminho, mb_substr($erro, 0, 500)]
        );
    }

    /** Por banca: PDFs guardados, copiados, com falha definitiva, pendentes e GB copiados. */
    public function resumo(string $destino): array
    {
        return $this->db->query(
            "select a.banca, count(*) as guardados,
                    count(*) filter (where b.situacao = 'ok') as copiados,
                    count(*) filter (where b.situacao = 'falha' and b.tentativas >= " . self::TENTATIVAS . ") as falhas,
                    count(*) filter (where b.arquivo_id is null or (b.situacao = 'falha' and b.tentativas < " . self::TENTATIVAS . ")) as pendentes,
                    round(coalesce(sum(b.bytes) filter (where b.situacao = 'ok'), 0) / 1e9, 2) as gb_copiados,
                    max(b.enviado_em) as ultimo_envio
               from diztudo.acervo_arquivos a
               left join diztudo.acervo_backups b on b.arquivo_id = a.id and b.destino = ?
              where a.documento_id is not null
              group by a.banca order by a.banca",
            [$destino]
        );
    }
}
