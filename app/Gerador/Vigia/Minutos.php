<?php

declare(strict_types=1);

namespace App\Gerador\Vigia;

use Carbon\CarbonImmutable;

/** Minutos inteiros (para baixo) entre dois instantes, como o vigia registra no log */
final class Minutos
{
    public static function entre(mixed $desde, CarbonImmutable $ate): int
    {
        return (int) floor(CarbonImmutable::instance($desde)->diffInMinutes($ate, false));
    }
}
