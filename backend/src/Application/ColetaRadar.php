<?php
declare(strict_types=1);
namespace DizTudo\Application;

use DizTudo\Domain\RegrasRadar;
use DizTudo\Infra\Db\Database;
use DizTudo\Infra\Radar\Pncp;
use DizTudo\Infra\Armazenamento\ClienteS3;

final class ColetaRadar
{
    public function __construct(private Database $db,private Pncp $pncp,private ClienteS3 $s3) {}

    public function coletar(string $tipo,string $de,string $ate,?int $modalidade): int
    {
        $exec=$this->db->one("insert into diztudo.radar_execucoes(fonte,periodo_inicio,periodo_fim) values ('PNCP',?,?) returning id",[$de,$ate])['id'];
        $n=0;
        try {
            for ($p=1;;$p++) {
                $l=$this->pncp->pagina($tipo,str_replace('-','',$de),str_replace('-','',$ate),$p,$modalidade);
                foreach ($l['data']??[] as $a) {
                    if ($this->ato($tipo,$a)) $n++;
                }
                if ($p >= (int)($l['totalPaginas']??0)) break;
                usleep(300000);
            }
            $this->db->execute("update diztudo.radar_execucoes set fim=now(),estado='concluida',atos=? where id=?",[$n,$exec]);
        } catch (\Throwable $e) {
            $this->db->execute("update diztudo.radar_execucoes set fim=now(),estado='falha',atos=?,erro=? where id=?",[$n,mb_substr($e->getMessage(),0,500),$exec]);
            throw $e;
        }
        return $n;
    }

    private function ato(string $tipo,array $a): bool
    {
        $texto=(string)($a['objetoContrato']??$a['objetoCompra']??'');
        if (!RegrasRadar::relevante($texto)) return false;
        $cnpj=(string)($a['orgaoEntidade']['cnpj']??'');
        $ano=(int)($a['anoContrato']??$a['anoCompra']??0);
        $seq=(int)($a['sequencialContrato']??$a['sequencialCompra']??0);
        $path=Pncp::caminho($cnpj,$ano,$seq,$tipo);
        $id=(string)($a['numeroControlePNCP']??"$cnpj/$tipo/$ano/$seq");
        // Liga contrato à compra apenas se o próprio PNCP fornecer o identificador.
        $chave=(string)($a['numeroControlePNCPCompra']??$id);
        $json=json_encode($a,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        $versao=hash('sha256',$json);
        $cert=$this->db->one('insert into diztudo.radar_certames(chave,orgao,cnpj,uf,esfera,titulo) values (?,?,?,?,?,?) on conflict(chave) do update set atualizado_em=now() returning id',
            [$chave,$a['orgaoEntidade']['razaoSocial']??$cnpj,$cnpj,$a['unidadeOrgao']['ufSigla']??null,$a['orgaoEntidade']['esferaId']??null,$texto])['id'];
        $url='https://pncp.gov.br/app/'.($tipo==='contrato'?'contratos':'editais')."/$cnpj/$ano/$seq";
        $banca=$tipo==='contrato'?($a['nomeRazaoSocialFornecedor']??null):null;
        $data=isset($a['dataPublicacaoPncp'])?substr($a['dataPublicacaoPncp'],0,10):null;
        $ato=$this->db->one('insert into diztudo.radar_atos(certame_id,fonte,identificador,versao,tipo,titulo,publicado_em,url,banca,processo,conteudo) values (?,?,?,?,?,?,?,?,?,?,cast(? as jsonb)) on conflict(fonte,identificador,versao) do update set coletado_em=now() returning id',
            [$cert,'PNCP',$id,$versao,$tipo==='contrato'?'contrato_publicado':'contratacao_publicada',$texto,$data,$url,$banca,$a['processo']??null,$json])['id'];
        $this->cargos($ato,null,$texto);
        foreach ($this->pncp->arquivos($path) as $doc) {
            $s=(int)($doc['sequencialDocumento']??0);
            if ($s<1) continue;
            $url='https://pncp.gov.br/api/'.$path.'/'.$s;
            $did=$this->db->one('insert into diztudo.radar_documentos(ato_id,url,nome,tipo) values (?,?,?,?) on conflict(ato_id,url) do update set nome=excluded.nome returning id',
                [$ato,$url,$doc['titulo']??"Documento $s",$doc['tipoDocumentoNome']??null])['id'];
            try {
                $bytes=$this->pncp->baixar($path,$s);
                if (!RegrasRadar::pdf($bytes)) {
                    $this->db->execute("update diztudo.radar_documentos set estado='nao_pdf',erro='Formato não suportado nesta versão' where id=? and estado<>'armazenado'",[$did]);
                    continue;
                }
                $sha=hash('sha256',$bytes); $obj="radar/sha256/$sha.pdf";
                if (!$this->s3->existe($obj)) $this->s3->guardar($obj,$bytes);
                if (!hash_equals($sha,hash('sha256',$this->s3->ler($obj)))) throw new \RuntimeException('Falha na verificação do objeto');
                $this->db->transaction(function() use($did,$sha,$obj,$bytes) {
                    $this->db->execute('insert into diztudo.radar_versoes_documentais(documento_id,sha256,objeto,bytes) values (?,?,?,?) on conflict do nothing',[$did,$sha,$obj,strlen($bytes)]);
                    $this->db->execute("update diztudo.radar_documentos set estado='armazenado',sha256=?,objeto=?,bytes=?,coletado_em=now(),erro=null where id=?",[$sha,$obj,strlen($bytes),$did]);
                });
                $this->extrair($ato,$did,$bytes);
            } catch (\Throwable $e) {
                $this->db->execute("update diztudo.radar_documentos set estado=case when estado='armazenado' then estado else 'falha' end,erro=? where id=?", [mb_substr($e->getMessage(),0,500),$did]);
            }
        }
        return true;
    }

    private function cargos(string $ato,?string $doc,string $texto): void
    {
        foreach (RegrasRadar::cargos($texto) as $c) {
            $chave=hash('sha256',json_encode([$ato,$doc,$c],JSON_THROW_ON_ERROR));
            $this->db->execute('insert into diztudo.radar_cargos(ato_id,documento_id,cargo,evidencia,confiabilidade,chave) values (?,?,?,?,?,?) on conflict do nothing',
                [$ato,$doc,$c['cargo'],$c['evidencia'],$c['confiabilidade'],$chave]);
        }
    }

    private function extrair(string $ato,string $doc,string $bytes): void
    {
        $tmp=tempnam(sys_get_temp_dir(),'radar_');
        if ($tmp===false) throw new \RuntimeException('Arquivo temporário indisponível');
        try {
            file_put_contents($tmp,$bytes);
            $bin=is_executable((getenv('HOME')?:'').'/bin/pdftotext')?(getenv('HOME').'/bin/pdftotext'):'pdftotext';
            $proc=proc_open([$bin,'-layout',$tmp,'-'],[0=>['pipe','r'],1=>['pipe','w'],2=>['file','/dev/null','a']],$pipes);
            if (!is_resource($proc)) throw new \RuntimeException('Extrator indisponível');
            fclose($pipes[0]);$texto=stream_get_contents($pipes[1],2000000);fclose($pipes[1]);
            if (proc_close($proc)===0 && $texto!==false) $this->cargos($ato,$doc,$texto);
        } finally {unlink($tmp);}
    }
}
