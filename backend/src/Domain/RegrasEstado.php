<?php
declare(strict_types=1);

namespace DizTudo\Domain;

/**
 * Regras do documento de estudo do candidato (o "estado" que a interface monta e envia).
 * O plano é calculado no navegador (é pessoal e precisa responder na hora); o servidor garante
 * que o que é gravado tem a forma e os limites esperados, e nada além disso.
 * Objetos chegam como stdClass (mantém {} diferente de []).
 */
final class RegrasEstado
{
    public const MAX_DADOS_BYTES = 2_000_000;
    public const MAX_PROVAS_BYTES = 8_000_000;
    public const MAX_DISCIPLINAS = 60;
    public const MAX_TOPICOS = RegrasEdital::MAX_TOPICOS;   // o plano do usuário aceita o que o edital estruturado traz
    public const MAX_PROVAS = 300;
    public const BANCAS = RegrasAcervo::BANCAS;
    public const FOCOS = ['fraco', 'equilibrio', 'cai'];

    private const DATA = '/^\d{4}-\d{2}-\d{2}$/';

    /** Confere o documento de dados; devolve-o como veio. */
    public static function validarDados(mixed $d, int $bytes): object
    {
        if (!is_object($d)) throw new ErroValidacao('Os dados devem ser um objeto.');
        if ($bytes > self::MAX_DADOS_BYTES) throw new ErroValidacao('Os dados passaram do tamanho máximo (2 MB).');

        self::texto($d, 'cargo', 300);
        self::texto($d, 'prog', 200_000);
        if (isset($d->banca) && $d->banca !== '' && !in_array($d->banca, self::BANCAS, true)) throw new ErroValidacao('Banca desconhecida.');
        if (isset($d->foco) && !in_array($d->foco, self::FOCOS, true)) throw new ErroValidacao('Foco do plano desconhecido.');
        if (isset($d->prova) && $d->prova !== '' && !self::dataValida($d->prova)) throw new ErroValidacao('Data da prova inválida.');

        if (isset($d->alvo)) {
            $a = $d->alvo;
            if (!is_object($a)) throw new ErroValidacao('Concurso-alvo inválido.');
            if (!in_array($a->modo ?? null, RegrasConsultaAcervo::SITUACOES, true)) throw new ErroValidacao('Modo do concurso-alvo inválido.');
            if (!in_array($a->banca ?? null, RegrasAcervo::BANCAS, true)) throw new ErroValidacao('Banca do concurso-alvo desconhecida.');
            self::texto($a, 'codigo', 120);
            self::texto($a, 'nome', 300);
            if (isset($a->dias)) self::faixa($a->dias, 1, 3650, 'Prazo de estudo');
        }
        if (isset($d->horas)) {
            if (!is_array($d->horas) || count($d->horas) !== 7) throw new ErroValidacao('As horas devem ter 7 dias (domingo a sábado).');
            foreach ($d->horas as $h) self::faixa($h, 0, 24, 'Horas por dia');
        }
        if (isset($d->horasDia)) {
            if (!is_object($d->horasDia)) throw new ErroValidacao('Horários especiais inválidos.');
            foreach (get_object_vars($d->horasDia) as $k => $h) {
                if (!self::dataValida((string)$k)) throw new ErroValidacao('Data de horário especial inválida.');
                self::faixa($h, 0, 24, 'Horas de um dia especial');
            }
        }

        $disc = $d->disc ?? [];
        if (!is_array($disc)) throw new ErroValidacao('Disciplinas inválidas.');
        if (count($disc) > self::MAX_DISCIPLINAS) throw new ErroValidacao('Edital com disciplinas demais.');
        foreach ($disc as $x) {
            if (!is_object($x) || !is_string($x->nome ?? null) || trim($x->nome) === '' || mb_strlen($x->nome) > 300) throw new ErroValidacao('Disciplina sem nome válido.');
            self::faixa($x->q ?? null, 0, 1000, 'Número de questões');
            self::faixa($x->auto ?? null, 1, 5, 'Autoavaliação');
            if (!is_array($x->top ?? null) || count($x->top) > self::MAX_TOPICOS) throw new ErroValidacao("Tópicos inválidos em {$x->nome}.");
            foreach ($x->top as $t) {
                if (!is_object($t) || !is_string($t->nome ?? null) || mb_strlen($t->nome) > 500) throw new ErroValidacao("Tópico inválido em {$x->nome}.");
                self::faixa($t->inc ?? 1, 0, 10, 'Incidência');
            }
        }

        if (isset($d->prof)) {
            if (!is_object($d->prof)) throw new ErroValidacao('Desempenho inválido.');
            foreach (get_object_vars($d->prof) as $p) {
                if (!is_object($p)) throw new ErroValidacao('Desempenho inválido.');
                self::faixa($p->p ?? null, 0, 1, 'Domínio');
                self::faixa($p->n ?? 0, 0, 1_000_000, 'Respostas');
                self::faixa($p->ok ?? 0, 0, $p->n ?? 0, 'Acertos');
            }
        }
        foreach (['done', 'estudos', 'agenda', 'remanejados', 'aulaFeita'] as $k) {
            if (isset($d->$k) && !is_object($d->$k)) throw new ErroValidacao("Campo $k inválido.");
        }
        foreach (['materiais', 'fila'] as $k) {
            if (isset($d->$k) && !is_array($d->$k)) throw new ErroValidacao("Campo $k inválido.");
        }
        return $d;
    }

    /** Confere a lista de provas importadas (cadernos e gabaritos). */
    public static function validarProvas(mixed $p, int $bytes): array
    {
        if (!is_array($p)) throw new ErroValidacao('As provas devem ser uma lista.');
        if ($bytes > self::MAX_PROVAS_BYTES) throw new ErroValidacao('As provas passaram do tamanho máximo (8 MB). Remova algumas.');
        if (count($p) > self::MAX_PROVAS) throw new ErroValidacao('Provas demais.');
        foreach ($p as $x) {
            if (!is_object($x) || !in_array($x->tipo ?? null, ['prova', 'gab'], true) || !is_string($x->id ?? null)) throw new ErroValidacao('Prova inválida.');
            if ($x->tipo === 'prova' && !is_array($x->itens ?? null)) throw new ErroValidacao('Prova sem itens.');
            if ($x->tipo === 'gab' && !is_object($x->resp ?? null)) throw new ErroValidacao('Gabarito sem respostas.');
        }
        return $p;
    }

    public static function dataValida(string $s): bool
    {
        if (!preg_match(self::DATA, $s)) return false;
        [$a, $m, $d] = array_map('intval', explode('-', $s));
        return checkdate($m, $d, $a);
    }

    private static function texto(object $d, string $campo, int $max): void
    {
        if (!isset($d->$campo)) return;
        if (!is_string($d->$campo) || mb_strlen($d->$campo) > $max) throw new ErroValidacao("Campo $campo inválido.");
    }

    private static function faixa(mixed $v, int|float $min, int|float $max, string $nome): void
    {
        if (!is_int($v) && !is_float($v)) throw new ErroValidacao("$nome deve ser um número.");
        if ($v < $min || $v > $max) throw new ErroValidacao("$nome fora da faixa ($min a $max).");
    }
}
