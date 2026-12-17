<?php

declare(strict_types=1);

namespace App\Gerador\Vigia;

use App\Enums\Gerador\LoteStatus;
use App\Gerador\DataSql;
use App\Models\Gerador\GeradorLote;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Lote em aberto de loja que não está em GERADOR_LOJAS: o despachante não prepara nem libera
 * (só loja com ATIVA = 'S'), então precisa de cadastro. Uma linha por loja.
 */
final class LojaSemCadastro implements Verificacao
{
    public function alertas(ContextoVigia $contexto): array
    {
        return GeradorLote::query()
            ->whereIn('STATUS', [LoteStatus::PENDENTE->value, LoteStatus::PREPARADO->value])
            ->whereNull('NOTIFICACAO_ID')
            ->where('PUBLICADO_EM', '>=', DataSql::de($contexto->desde))
            ->whereNotExists(fn (Builder $q) => $q->select(DB::raw(1))
                ->from('GERADOR_LOJAS')
                ->whereColumn('GERADOR_LOJAS.LOJA', 'GERADOR_LOTES.LOJA'))
            ->orderBy('LOTE_ID')
            ->get(['LOTE_ID', 'LOJA', 'PUBLICADO_EM'])
            ->groupBy(fn (GeradorLote $l): int => (int) $l->LOJA)
            ->map(fn (Collection $lotes, int $loja): Alerta => new Alerta('gerador.vigia.loja_sem_cadastro', [
                'loja' => $loja,
                'lote_id' => (int) $lotes->first()->LOTE_ID,
                'lotes' => $lotes->count(),
                'minutos' => Minutos::entre($lotes->first()->PUBLICADO_EM, $contexto->agora),
            ]))
            ->values()
            ->all();
    }
}
