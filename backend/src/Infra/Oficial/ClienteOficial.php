<?php
declare(strict_types=1);

namespace DizTudo\Infra\Oficial;

/**
 * Site oficial de uma banca lido página a página (lista de concursos e página de cada concurso com os PDFs).
 * Cada banca tem a sua implementação; AcervoService::sincronizarOficial faz o resto (código "portal-{id}", ano, gravação).
 */
interface ClienteOficial
{
    /** @return array<string, array{nome:string, fase:string, ano?:?int}> id do concurso no site => nome, fase e, quando o site informa, o ano */
    public function listar(): array;

    /** @return list<array{nome_arquivo:string, tipo:string, url:string, rotulo:string, data:?string}> */
    public function arquivos(string $id): array;

    /** O endereço é um arquivo deste site? (escolhe o cliente que baixa) */
    public function atende(string $url): bool;

    /** @return array{bytes:string, tipo:?string} */
    public function baixar(string $url): array;
}
