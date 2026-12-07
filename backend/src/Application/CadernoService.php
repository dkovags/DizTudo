<?php
declare(strict_types=1);

namespace DizTudo\Application;

use DizTudo\Domain\RegrasQuestoes;
use DizTudo\Repository\ItensRepository;
use DizTudo\Repository\QuestoesRepository;

/**
 * Monta um caderno com questões reais do acervo:
 *  - "recorrentes": primeiro as questões cujas parecidas a banca mais repetiu (famílias maiores), de qualquer assunto;
 *  - "assuntos": vagas divididas pelos assuntos na proporção do que a banca mais cobra, e dentro de cada assunto
 *    as mais recorrentes primeiro.
 * Uma questão por família, para o caderno não trazer duas quase iguais.
 */
final class CadernoService
{
    public function __construct(private readonly ItensRepository $itens, private readonly QuestoesRepository $questoes)
    {
    }

    /** @param array{banca:string, disciplina:string, assunto:?string, desde:?int, n:int, criterio:string} $f */
    public function montar(array $f): array
    {
        $cand = $this->itens->candidatas($f['banca'], $f['disciplina'], $f['assunto'], $f['desde'], $f['n']);
        if ($f['criterio'] === 'assuntos' && $f['assunto'] === null) {
            $porAssunto = [];
            foreach ($cand as $c) $porAssunto[(string)$c['assunto']][] = $c;
            $cotas = RegrasQuestoes::cotas($f['n'], $this->questoes->pesosAssuntos($f['banca'], $f['disciplina'], $f['desde']),
                array_map('count', $porAssunto));
            $escolhidas = [];
            foreach ($cotas as $a => $q) $escolhidas = array_merge($escolhidas, array_slice($porAssunto[$a], 0, $q));
            usort($escolhidas, fn($a, $b) => (int)$b['freq'] <=> (int)$a['freq']);
        } else {
            $escolhidas = array_slice($cand, 0, $f['n']);
        }
        $nomes = RegrasQuestoes::assuntos()[$f['disciplina']] ?? [];
        $questoes = array_map(fn($q) => [
            'id' => (string)$q['id'], 'tipo' => (json_decode((string)$q['alternativas'], true) ?: []) === [] ? 'CE' : 'ME',   // sem alternativas: certo ou errado
            'enunciado' => $q['enunciado'], 'alternativas' => json_decode((string)$q['alternativas'], true) ?: [],
            'contexto' => $q['contexto'], 'base' => $q['base'], 'gabarito' => $q['gabarito'],
            'concurso' => $q['concurso'], 'ano' => $q['ano'] !== null ? (int)$q['ano'] : null,
            'disciplina' => $q['disciplina'], 'assunto' => $q['assunto'], 'nomeAssunto' => $nomes[$q['assunto'] ?? ''] ?? null,
            'vezes' => (int)$q['freq'], 'outras' => $q['outras'],
        ], $this->itens->detalhes(array_map(fn($c) => (string)$c['id'], $escolhidas)));
        return ['questoes' => $questoes, 'disponiveis' => count($cand)];
    }
}
