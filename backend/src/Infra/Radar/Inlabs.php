<?php
declare(strict_types=1);
namespace DizTudo\Infra\Radar;

use DizTudo\Domain\RegrasRadar;

/** Leitura de XML oficial INLabs, sem rede, entidades externas ou extração de ZIP no disco. */
final class Inlabs
{
    public static function artigo(string $xml): ?array
    {
        if(strlen($xml)>10*1024*1024 || preg_match('/<!DOCTYPE|<!ENTITY/i',$xml)) throw new \RuntimeException('XML fora dos limites');
        $d=new \DOMDocument();
        if(!@$d->loadXML($xml,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING)) throw new \RuntimeException('XML inválido');
        $a=$d->getElementsByTagName('article')->item(0);
        if(!$a instanceof \DOMElement) return null;
        $campo=static function(string $nome) use($a):string {
            return trim($a->getElementsByTagName($nome)->item(0)?->textContent??'');
        };
        $titulo=$campo('Identifica'); $ementa=$campo('Ementa');
        $body=preg_replace('~</(?:p|tr|div|li|br)>|<br\s*/?>~i',"\n",$campo('Texto'));
        $texto=html_entity_decode(strip_tags($body??''),ENT_QUOTES|ENT_HTML5,'UTF-8');
        $texto=$titulo."\n".$ementa."\n".$texto;
        if(!RegrasRadar::relevante($texto)) return null;
        $tipo=self::tipo($titulo."\n".$ementa."\n".$texto);
        if($tipo===null) return null;
        $date=$a->getAttribute('pubDate');
        $dt=\DateTimeImmutable::createFromFormat('!d/m/Y',$date)?:\DateTimeImmutable::createFromFormat('!Y-m-d',$date);
        if(!$dt || !in_array($date,[$dt->format('d/m/Y'),$dt->format('Y-m-d')],true)) throw new \RuntimeException('Data DOU inválida');
        $id=trim($a->getAttribute('id'));
        if($id==='') throw new \RuntimeException('Identificador INLabs ausente');
        $org=trim($a->getAttribute('artCategory'));
        if($org==='') $org=trim($a->getAttribute('artCategoryName'));
        if($org==='') throw new \RuntimeException('Órgão publicador ausente');
        return ['id'=>$id,'data'=>$dt->format('Y-m-d'),'orgao'=>$org,'titulo'=>$titulo?:$ementa,'texto'=>$texto,'tipo'=>$tipo,'secao'=>$a->getAttribute('pubName'),'pagina'=>$a->getAttribute('numberPage')];
    }

    public static function tipo(string $s): ?string
    {
        // O ato deve tratar do próprio certame; excluir atos individuais de pessoal.
        if(preg_match('/\b(?:nomear|exonerar|aposentar|tornar sem efeito a nomeação)\b/iu',$s)
           && !preg_match('/(?:comiss[aã]o|autoriza.{0,100}realiza[cç][aã]o)/isu',$s)) return null;
        if(preg_match('/(?:revog|cancel|suspend|suspens).{0,140}concurso/isu',$s)) return 'suspensao_revogacao_a_validar';
        if(preg_match('/(?:autoriza[^\n.]{0,150}(?:realiza[cç][aã]o|abertura)\s+(?:de|do)\s+concurso|(?:realiza[cç][aã]o|abertura)\s+(?:de|do)\s+concurso[^\n.]{0,60}autorizad)/iu',$s)) return 'autorizacao_a_validar';
        if(preg_match('/(?:comiss[aã]o|grupo de trabalho).{0,150}(?:concurso|certame)/isu',$s)) return 'comissao_a_validar';
        if(preg_match('/(?:contrata[cç][aã]o|extrato de contrato|inexigibilidade|dispensa).{0,700}(?:concurso|certame)/isu',$s)) return 'contratacao_a_validar';
        return null;
    }

    /** Itera somente XML, sem extrair nomes de arquivo fornecidos pelo ZIP. */
    public static function arquivos(string $path): \Generator
    {
        if(!is_file($path)) throw new \RuntimeException('Arquivo inexistente');
        if(strtolower(pathinfo($path,PATHINFO_EXTENSION))==='xml') {
            if(filesize($path)>10*1024*1024) throw new \RuntimeException('XML grande');
            yield basename($path)=>file_get_contents($path);
            return;
        }
        $z=new \ZipArchive();
        if($z->open($path,\ZipArchive::RDONLY)!==true) throw new \RuntimeException('ZIP inválido');
        try {
            if($z->numFiles>30000) throw new \RuntimeException('ZIP fora dos limites');
            $total=0;
            for($i=0;$i<$z->numFiles;$i++){
                $st=$z->statIndex($i);
                if(!$st||!preg_match('/\.xml$/i',$st['name'])) continue;
                if($st['size']>10*1024*1024 || ($total+=$st['size'])>500*1024*1024) throw new \RuntimeException('ZIP fora dos limites');
                $bytes=$z->getFromIndex($i,10*1024*1024+1);
                if($bytes===false||strlen($bytes)!==$st['size']) throw new \RuntimeException('XML incompleto');
                yield basename($st['name'])=>$bytes;
            }
        } finally {$z->close();}
    }
}
