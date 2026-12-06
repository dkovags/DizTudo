<?php
declare(strict_types=1);

namespace DizTudo\Infra\Oficial;

/**
 * Site oficial cujo concurso vem com nome, fase e ano junto dos arquivos (uma API por concurso). Com ele, a lista pode trazer
 * só os números dos concursos, sem nome.
 */
interface ComDadosDoConcurso
{
    /** @return array{nome:string, fase:?string, ano:?int, arquivos:list<array{nome_arquivo:string, tipo:string, url:string, rotulo:string, data:?string}>}|null null: concurso inexistente */
    public function concurso(string $id): ?array;
}
