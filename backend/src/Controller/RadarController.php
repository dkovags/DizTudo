<?php
declare(strict_types=1);
namespace DizTudo\Controller;
use DizTudo\Application\Config;
use DizTudo\Application\Contexto;
use DizTudo\Http\Request;
use DizTudo\Http\Response;
use DizTudo\Http\HttpException;
use DizTudo\Infra\Db\Database;
use DizTudo\Infra\Radar\AcervoRadar;

final class RadarController
{
    public function __construct(private Database $db,private Config $config){}
    private function exigirAtivo(): void
    {
        if ($this->config->get('radar.habilitado', false) !== true) {
            throw new HttpException(503, 'Radar DizTudo em homologação. A consulta será disponibilizada após a ativação.', 'radar_em_homologacao');
        }
    }
    public function listar(Request $r,Contexto $c): Response
    {
        $this->exigirAtivo();
        $q=mb_substr(trim((string)($r->query['q']??'')),0,150);
        $cargo=mb_substr(trim((string)($r->query['cargo']??'')),0,150);
        $p=max(1,min(10000,(int)($r->query['pagina']??1)));
        $situacao=(string)($r->query['situacao']??'');
        if(!in_array($situacao,['','indicio_pre_edital','situacao_a_verificar','edital_publicado','cancelado','revogado','suspenso'],true)) $situacao='';
        $rows=$this->db->query("select c.id,c.orgao,c.uf,c.titulo,c.esfera,c.atualizado_em,s.situacao,s.ultima_evidencia,s.data_evidencia,
            (select max(a.publicado_em) from radar.atos a where a.certame_id=c.id) ultima_publicacao
            from radar.certames c join radar.situacao s on s.certame_id=c.id where (?='' or s.situacao=?) and (c.orgao ilike ? or c.titulo ilike ? or exists(select 1 from radar.atos a where a.certame_id=c.id and a.banca ilike ?))
            and (?='' or exists(select 1 from radar.atos a join radar.cargos k on k.ato_id=a.id where a.certame_id=c.id and (k.cargo ilike ? or k.especialidade ilike ?)))
            order by ultima_publicacao desc nulls last,c.id desc limit 31 offset ?",[$situacao,$situacao,"%$q%","%$q%","%$q%",$cargo,"%$cargo%","%$cargo%",($p-1)*30]);
        return Response::json(['certames'=>array_slice($rows,0,30),'mais'=>count($rows)>30]);
    }
    public function detalhe(Request $r,Contexto $c): Response
    {
        $this->exigirAtivo();
        $id=$r->rota['id']??'';
        if(!ctype_digit($id)||!($cert=$this->db->one('select c.*,s.situacao,s.ultima_evidencia,s.data_evidencia from radar.certames c join radar.situacao s on s.certame_id=c.id where c.id=?',[$id]))) throw HttpException::naoEncontrado('Certame não encontrado');
        $atos=$this->db->query("select id,tipo,titulo,publicado_em,url,banca,processo,conteudo->>'data_ato' as data_ato from radar.atos where certame_id=? order by publicado_em desc nulls last,id desc",[$id]);
        foreach($atos as &$a){
            $a['documentos']=$this->db->query('select id,nome,tipo,url,estado,sha256,bytes,coletado_em from radar.documentos where ato_id=? order by id',[$a['id']]);
            $a['cargos']=$this->db->query('select cargo,area,especialidade,escolaridade,localidade,vagas,cadastro_reserva,remuneracao,jornada,evidencia,confiabilidade,documento_id from radar.cargos where ato_id=? order by cargo',[$a['id']]);
        }
        unset($a);
        foreach($atos as &$a) foreach($a['documentos'] as &$d) {
            $d['versoes']=$this->db->query('select sha256,bytes,coletado_em from radar.versoes_documentais where documento_id=? order by coletado_em desc',[$d['id']]);
        }
        unset($a,$d);
        return Response::json(['certame'=>$cert,'atos'=>$atos]);
    }
    public function documento(Request $r,Contexto $c): Response
    {
        $this->exigirAtivo();
        $id=$r->rota['id']??'';
        $sha=(string)($r->query['sha256']??'');
        if(!ctype_digit($id)||($sha!==''&&!preg_match('/^[a-f0-9]{64}$/D',$sha))) throw HttpException::naoEncontrado('Documento inválido');
        $d=$sha===''?$this->db->one("select objeto,sha256 from radar.documentos where id=? and estado='armazenado'",[$id]):$this->db->one('select objeto,sha256 from radar.versoes_documentais where documento_id=? and sha256=?',[$id,$sha]);
        if(!$d) throw HttpException::naoEncontrado('Documento ainda não armazenado');
        if(str_starts_with($d['objeto'],'db-stage/sha256/')){
            // Somente lote inicial no banco isolado. Não criar objetos staging na produção.
            if(!preg_match('~^db-stage/sha256/([a-f0-9]{64})\.(xlsx|pdf)$~D',$d['objeto'],$m)||!hash_equals($d['sha256'],$m[1])) throw new \RuntimeException('Chave staging inválida');
            $original=$this->db->one("select encode(original,'hex') as dados from radar.staging_originais where sha256=?",[$d['sha256']]);
            if(!$original||($bytes=hex2bin($original['dados']))===false) throw HttpException::naoEncontrado('Original staging indisponível');
        }else{
            $bytes=AcervoRadar::abrir($this->config)->ler($d['objeto']);
        }
        if(!hash_equals($d['sha256'],hash('sha256',$bytes))) throw new \RuntimeException('Documento não confere');
        $ext=pathinfo($d['objeto'],PATHINFO_EXTENSION);
        $mime=match($ext){'xml'=>'application/xml','xlsx'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet','pdf'=>'application/pdf',default=>throw new \RuntimeException('Formato não suportado')};
        $resp=Response::binario($bytes,$mime);
        $resp->cabecalhos['X-Content-Type-Options']='nosniff';
        $resp->cabecalhos['Content-Disposition']='attachment; filename="radar-'.$id.'.'.$ext.'"';
        return $resp;
    }
}
