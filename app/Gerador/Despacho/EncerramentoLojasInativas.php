<?php

declare(strict_types=1);

namespace App\Gerador\Despacho;

use App\Enums\Gerador\LoteStatus;
use App\Models\Gerador\GeradorLote;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Spec 7: loja que ficou inativa leva os lotes pendentes para SEM_ITENS com o motivo.
 * Só PENDENTE/PREPARADO/ERRO sem reserva: lote reservado numa notificação segue o caminho dela.
 * Loja que não está em GERADOR_LOJAS não é tocada (o vigia avisa).
 */
final class EncerramentoLojasInativas
{
    /** Motivo gravado em ERRO_MSG dos lotes de loja inativa */
    public const MOTIVO = 'loja inativa';

    /** @return int lotes encerrados */
    public function encerrar(): int
    {
        return GeradorLote::query()
            ->whereIn('STATUS', [LoteStatus::PENDENTE->value, LoteStatus::PREPARADO->value, LoteStatus::ERRO->value])
            ->whereNull('NOTIFICACAO_ID')
            ->whereExists(fn (Builder $q) => $q->select(DB::raw(1))
                ->from('GERADOR_LOJAS')
                ->whereColumn('GERADOR_LOJAS.LOJA', 'GERADOR_LOTES.LOJA')
                ->where(fn (Builder $q) => $q->where('GERADOR_LOJAS.ATIVA', '<>', 'S')->orWhereNull('GERADOR_LOJAS.ATIVA')))
            ->update(['STATUS' => LoteStatus::SEM_ITENS->value, 'ERRO_MSG' => self::MOTIVO]);
    }
}
