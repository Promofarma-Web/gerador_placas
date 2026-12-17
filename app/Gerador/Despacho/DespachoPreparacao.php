<?php

declare(strict_types=1);

namespace App\Gerador\Despacho;

use App\Enums\Gerador\LoteStatus;
use App\Gerador\FiltroLojaAtiva;
use App\Jobs\PrepararLote;
use App\Models\Gerador\GeradorLote;
use Illuminate\Database\Query\Builder;
use Throwable;

/**
 * PENDENTE (e ERRO com TENTATIVAS < máximo) → PREPARANDO, um UPDATE condicional por lote:
 * só o despachante cujo UPDATE mudou a linha enfileira o PrepararLote (nunca dois jobs para o mesmo lote).
 */
final class DespachoPreparacao
{
    /** @return int jobs PrepararLote enfileirados */
    public function despachar(): int
    {
        $max = (int) config('gerador.tentativas_max');

        $candidatos = GeradorLote::query()
            ->whereNull('NOTIFICACAO_ID')
            ->where(fn ($q) => $q->where('STATUS', LoteStatus::PENDENTE->value)
                ->orWhere(fn ($q) => $q->where('STATUS', LoteStatus::ERRO->value)->where('TENTATIVAS', '<', $max)))
            ->whereExists(fn (Builder $q) => FiltroLojaAtiva::deLotes($q))
            ->orderBy('LOTE_ID')
            ->get(['LOTE_ID', 'STATUS']);

        $despachados = 0;
        foreach ($candidatos as $lote) {
            $mudou = GeradorLote::query()
                ->whereKey($lote->LOTE_ID)
                ->whereNull('NOTIFICACAO_ID')
                ->where('STATUS', $lote->STATUS->value)
                ->when($lote->STATUS === LoteStatus::ERRO, fn ($q) => $q->where('TENTATIVAS', '<', $max))
                ->update(['STATUS' => LoteStatus::PREPARANDO->value]);

            if ($mudou !== 1) {
                continue;
            }

            try {
                PrepararLote::dispatch((int) $lote->LOTE_ID);
                $despachados++;
            } catch (Throwable $e) {
                // Sem job na fila o lote ficaria PREPARANDO para sempre: volta ao status de antes
                GeradorLote::query()
                    ->whereKey($lote->LOTE_ID)
                    ->where('STATUS', LoteStatus::PREPARANDO->value)
                    ->update(['STATUS' => $lote->STATUS->value]);

                throw $e;
            }
        }

        return $despachados;
    }
}
