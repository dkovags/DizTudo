<?php
declare(strict_types=1);

namespace DizTudo\Infra\Oficial;

/**
 * Site oficial cujo id do concurso na lista muda de uma leitura para outra (IADES: o id de ProcessoSeletivo.aspx vem
 * embaralhado a cada página). O código do evento não pode sair dele: sai de algo fixo na página do concurso, e o que
 * reconhece o concurso na lista, antes de abrir a página, é o nome.
 */
interface ComIdInstavel
{
    /** Chave do concurso na lista, igual em todas as leituras; null quando não há como reconhecer (sem nome). */
    public function chaveDaLista(string $nome): ?string;

    /**
     * Id fixo do concurso, tirado dos arquivos da página; null quando ainda não há arquivo.
     * @param list<array{url:string}> $arquivos
     */
    public function idEstavel(array $arquivos): ?string;
}
