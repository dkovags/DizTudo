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
    public function listar(Request $r,Contexto $c): Response
    {
        $q=mb_substr(trim((string)($r->query['q']??'')),0,150);
        $cargo=mb_substr(trim((string)($r->query['cargo']??'')),0,150);
        $p=max(1,min(10000,(int)($r->query['pagina']??1)));
        $rows=$this->db->query("select c.id,c.orgao,c.uf,c.titulo,c.esfera,c.atualizado_em,
            (select max(a.publicado_em) from diztudo.radar_atos a where a.certame_id=c.id) ultima_publicacao
            from diztudo.radar_certames c where (c.orgao ilike ? or c.titulo ilike ? or exists(select 1 from diztudo.radar_atos a where a.certame_id=c.id and a.banca ilike ?))
            and (?='' or exists(select 1 from diztudo.radar_atos a join diztudo.radar_cargos k on k.ato_id=a.id where a.certame_id=c.id and (k.cargo ilike ? or k.especialidade ilike ?)))
            order by ultima_publicacao desc nulls last,c.id desc limit 31 offset ?",["%$q%","%$q%","%$q%",$cargo,"%$cargo%","%$cargo%",($p-1)*30]);
        return Response::json(['certames'=>array_slice($rows,0,30),'mais'=>count($rows)>30]);
    }
    public function detalhe(Request $r,Contexto $c): Response
    {
        $id=$r->rota['id']??'';
        if(!ctype_digit($id)||!($cert=$this->db->one('select * from diztudo.radar_certames where id=?',[$id]))) throw HttpException::naoEncontrado('Certame não encontrado');
        $atos=$this->db->query('select id,tipo,titulo,publicado_em,url,banca,processo from diztudo.radar_atos where certame_id=? order by publicado_em desc nulls last,id desc',[$id]);
        foreach($atos as &$a){
            $a['documentos']=$this->db->query('select id,nome,tipo,url,estado,sha256,bytes,coletado_em from diztudo.radar_documentos where ato_id=? order by id',[$a['id']]);
            $a['cargos']=$this->db->query('select cargo,area,especialidade,escolaridade,localidade,vagas,cadastro_reserva,remuneracao,jornada,evidencia,confiabilidade,documento_id from diztudo.radar_cargos where ato_id=? order by cargo',[$a['id']]);
        }
        return Response::json(['certame'=>$cert,'atos'=>$atos]);
    }
    public function documento(Request $r,Contexto $c): Response
    {
        $id=$r->rota['id']??'';
        if(!ctype_digit($id)||!($d=$this->db->one("select objeto,sha256 from diztudo.radar_documentos where id=? and estado='armazenado'",[$id]))) throw HttpException::naoEncontrado('Documento ainda não armazenado');
        $bytes=AcervoRadar::abrir($this->config)->ler($d['objeto']);
        if(!hash_equals($d['sha256'],hash('sha256',$bytes))) throw new \RuntimeException('Documento não confere');
        $ext=str_ends_with($d['objeto'],'.xml')?'xml':'pdf';
        $resp=Response::binario($bytes,$ext==='xml'?'application/xml':'application/pdf');
        $resp->cabecalhos['X-Content-Type-Options']='nosniff';
        $resp->cabecalhos['Content-Disposition']='attachment; filename="radar-'.$id.'.'.$ext.'"';
        return $resp;
    }
}
