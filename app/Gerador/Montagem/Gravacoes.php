<?php

declare(strict_types=1);

namespace App\Gerador\Montagem;

use App\Enums\Gerador\Modo;

/** Único ponto que escolhe a gravação pelo modo da notificação */
final readonly class Gravacoes
{
    public function __construct(
        private GravacaoProducao $producao,
        private GravacaoSombra $sombra,
    ) {}

    /** Só PRODUCAO grava requisições; qualquer outro valor (inclusive nulo) cai em sombra, o lado seguro */
    public function para(?Modo $modo): Gravacao
    {
        return $modo === Modo::PRODUCAO ? $this->producao : $this->sombra;
    }
}
