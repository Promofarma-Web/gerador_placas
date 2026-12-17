<?php

declare(strict_types=1);

namespace App\Gerador\Vigia;

use App\Enums\Gerador\Modo;
use App\Gerador\DataSql;
use App\Gerador\LotesLiberaveis;
use App\Models\Gerador\GeradorLote;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class LotesDaNoite
{
    /**
     * Lotes do modo atual publicados na janela desta noite (janela_inicio de ontem até o H de hoje da loja),
     * de lojas ativas cujo H de hoje já passou, com LIBERAR_A_PARTIR até hoje. Inclui os já finalizados.
     *
     * @param  Collection<int, string>  $lojas
     * @return Collection<int, Collection<int, GeradorLote>> por loja
     */
    public function porLoja(Collection $lojas, CarbonImmutable $agora): Collection
    {
        $inicio = $agora->subDay()->setTimeFromTimeString((string) config('gerador.janela_inicio'));

        return GeradorLote::query()
            ->where('MODO', Modo::atual()->value)
            ->where('PUBLICADO_EM', '>=', DataSql::de($inicio))
            ->where('PUBLICADO_EM', '<', DataSql::de($agora))
            ->whereExists(fn (Builder $q) => $q->select(DB::raw(1))
                ->from('GERADOR_LOJAS')
                ->whereColumn('GERADOR_LOJAS.LOJA', 'GERADOR_LOTES.LOJA')
                ->where('GERADOR_LOJAS.ATIVA', 'S'))
            ->orderBy('LOTE_ID')
            ->get(['LOTE_ID', 'LOJA', 'STATUS', 'PUBLICADO_EM', 'LIBERAR_A_PARTIR', 'NOTIFICACAO_ID'])
            ->filter(function (GeradorLote $l) use ($lojas, $agora): bool {
                $h = LotesLiberaveis::hojeAs($lojas->get((int) $l->LOJA, '07:00'), $agora);

                return $h->lte($agora)
                    && CarbonImmutable::instance($l->PUBLICADO_EM)->lt($h)
                    && ($l->LIBERAR_A_PARTIR === null || CarbonImmutable::instance($l->LIBERAR_A_PARTIR)->startOfDay()->lte($agora->startOfDay()));
            })
            ->groupBy(fn (GeradorLote $l): int => (int) $l->LOJA);
    }
}
