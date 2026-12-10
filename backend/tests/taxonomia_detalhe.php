<?php
declare(strict_types=1);
require __DIR__.'/../src/bootstrap.php';
use DizTudo\Infra\Db\Database;
use DizTudo\Repository\TaxonomiaPrepRepository;
final class FakeTaxDb implements Database {
    public array $calls = [];
    public function query(string $sql, array $params=[]): array { $this->calls[]=[$sql,$params]; return [['id'=>'1','ocorrencias'=>'2']]; }
    public function one(string $sql, array $params=[]): ?array { $this->calls[]=[$sql,$params]; return ['total'=>'65']; }
    public function execute(string $sql,array $params=[]): void { throw new RuntimeException('Escrita inesperada'); }
    public function transaction(callable $fn): mixed { return $fn(); }
}
$db = new FakeTaxDb();
$r = new TaxonomiaPrepRepository($db);
foreach (['disciplinas','conceitos','novos','aliases','confirmados','ocorrencias','orfas','homologados'] as $tipo) {
    $d=$r->detalhe($tipo, "x' OR 1=1", 99);
    [$sql,$params]=end($db->calls);
    if ($d['pagina']!==3 || $d['total']!==65 || $d['limite']!==30 || $d['linhas'][0]['ocorrencias']!==2 || !str_contains($sql,'limit 30 offset 60') || str_contains($sql,"x' OR") || $params!==["x' OR 1=1"]) throw new RuntimeException($tipo);
}
try {$r->detalhe('invalid','',1);throw new RuntimeException('tipo aceito');}catch(InvalidArgumentException $e){}
echo "Detalhamento: 8 indicadores e paginação OK\n";
