<?php

namespace App\Enums\Gerador;

enum Modo: string
{
    // Valores iguais aos gravados na coluna MODO; a configuração usa minúsculas.
    case SOMBRA = 'SOMBRA';
    case PRODUCAO = 'PRODUCAO';

    /** Modo de config('gerador.modo'); qualquer valor desconhecido cai em SOMBRA. */
    public static function atual(): self
    {
        return self::tryFrom(strtoupper((string) config('gerador.modo'))) ?? self::SOMBRA;
    }
}
