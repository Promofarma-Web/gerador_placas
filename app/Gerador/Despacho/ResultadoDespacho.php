<?php

declare(strict_types=1);

namespace App\Gerador\Despacho;

/** Contagens de uma rodada do despachante */
final readonly class ResultadoDespacho
{
    public function __construct(
        public int $inativas,
        public int $preparar,
        public int $liberar,
    ) {}
}
