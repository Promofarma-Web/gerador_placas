<?php

declare(strict_types=1);

namespace App\Gerador;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Subconsulta do EXISTS: loja que existe em GERADOR_LOJAS com ATIVA = 'S' (carga de LOJAS.ATIVA, spec 7).
 * Usada pelo despacho (o que preparar e liberar) e pelo vigia (lotes da noite).
 */
final class FiltroLojaAtiva
{
    public static function deLotes(Builder $q): void
    {
        self::daColuna($q, 'GERADOR_LOTES.LOJA');
    }

    public static function deNotificacoes(Builder $q): void
    {
        self::daColuna($q, 'GERADOR_NOTIFICACOES.LOJA');
    }

    private static function daColuna(Builder $q, string $coluna): void
    {
        $q->select(DB::raw(1))
            ->from('GERADOR_LOJAS')
            ->whereColumn('GERADOR_LOJAS.LOJA', $coluna)
            ->where('GERADOR_LOJAS.ATIVA', 'S');
    }
}
