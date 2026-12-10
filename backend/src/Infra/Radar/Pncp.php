<?php
declare(strict_types=1);
namespace DizTudo\Infra\Radar;

final class Pncp
{
    private const BASE = 'https://pncp.gov.br/api/';
    /** Somente URLs construídas internamente, HTTPS, sem redirecionamento. */
    private function obter(string $path, int $limite): string
    {
        $c = curl_init(self::BASE . $path);
        $bytes = '';
        curl_setopt_array($c,[CURLOPT_CONNECTTIMEOUT=>15,CURLOPT_TIMEOUT=>90,
            CURLOPT_FOLLOWLOCATION=>false,CURLOPT_USERAGENT=>'DizTudo Radar/0.1',
            CURLOPT_WRITEFUNCTION=>static function($ch,string $bloco) use (&$bytes,$limite): int {
                if (strlen($bytes)+strlen($bloco)>$limite) return 0;
                $bytes.=$bloco; return strlen($bloco);
            }]);
        $ok = curl_exec($c); $status = curl_getinfo($c,CURLINFO_RESPONSE_CODE); curl_close($c);
        if ($status===204) return '';
        if ($ok===false || $status!==200) throw new \RuntimeException("PNCP HTTP $status ou limite excedido");
        return $bytes;
    }

    public function json(string $path): array
    {
        $s=$this->obter($path,20*1024*1024);
        return $s===''?[]:json_decode($s,true,512,JSON_THROW_ON_ERROR);
    }

    /** Página de publicações de contratos ou contratações. */
    public function pagina(string $tipo,string $de,string $ate,int $pag,?int $modalidade=null): array
    {
        $params=['dataInicial'=>$de,'dataFinal'=>$ate,'pagina'=>$pag,'tamanhoPagina'=>100];
        if ($modalidade!==null) $params['codigoModalidadeContratacao']=$modalidade;
        $path=$tipo==='contrato'?'contratos':'contratacoes/publicacao';
        return $this->json('consulta/v1/'.$path.'?'.http_build_query($params));
    }

    public static function caminho(string $cnpj,int $ano,int $seq,string $tipo): string
    {
        if (!preg_match('/^\d{14}$/D',$cnpj)||$ano<2021||$seq<1||!in_array($tipo,['contrato','compra'],true))
            throw new \InvalidArgumentException('Identificador PNCP inválido');
        return 'pncp/v1/orgaos/'.$cnpj.'/'.($tipo==='contrato'?'contratos':'compras').'/'.$ano.'/'.$seq.'/arquivos';
    }

    public function arquivos(string $path): array { return $this->json($path); }
    public function baixar(string $path,int $seq): string
    {
        if ($seq<1) throw new \InvalidArgumentException('Sequencial inválido');
        return $this->obter($path.'/'.$seq,30*1024*1024);
    }
}
