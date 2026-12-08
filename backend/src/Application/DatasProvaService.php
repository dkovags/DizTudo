<?php
declare(strict_types=1);

namespace DizTudo\Application;

use DizTudo\Domain\RegrasEdital;
use DizTudo\Infra\Db\ErroBanco;
use DizTudo\Repository\AcervoRepository;
use DizTudo\Repository\EditaisRepository;

/**
 * Data de aplicação das provas objetivas lida no texto dos editais de abertura e das retificações, sem IA (pedido do Diego
 * em 08/12/2026): o cronograma do edital de abertura costuma trazer a data, e as retificações e mudanças de data trazem a
 * nova. Cada edital é lido uma vez (diztudo.edital_datas, migração 046) e o concurso fica com a data do documento publicado
 * por último. A extração com a IA continua gravando a data quando o concurso ainda não tem nenhuma.
 */
final class DatasProvaService
{
    public function __construct(
        private readonly EditaisRepository $editais,
        private readonly AcervoRepository $acervo,
    ) {
    }

    /** @return array{lidos:int, com_data:int, falhas:int, motivo:string} */
    public function processar(callable $log, int $limiteSegundos = 120, int $max = 400): array
    {
        $r = ['lidos' => 0, 'com_data' => 0, 'falhas' => 0, 'motivo' => 'fila vazia'];
        $inicio = time();
        foreach ($this->editais->pendentesData($max) as $ed) {
            if (time() - $inicio > $limiteSegundos) { $r['motivo'] = 'tempo'; break; }
            try {
                $data = RegrasEdital::dataProvaCronograma((string)$this->acervo->texto($ed['id']), $ed['ano']);
                $this->editais->registrarData($ed['id'], $data);
                $r['lidos']++;
                if ($data !== null) $r['com_data']++;
            } catch (ErroBanco $e) {
                $r['motivo'] = 'banco indisponível';
                $log("datas da prova: edital {$ed['id']}: " . $e->getMessage());
                break;
            } catch (\Throwable $e) {
                $r['falhas']++;
                try {
                    $this->editais->registrarData($ed['id'], null, $e->getMessage());
                } catch (\Throwable) {
                }
            }
        }
        return $r;
    }
}
