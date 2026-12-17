<?php

declare(strict_types=1);

namespace App\Gerador\Vigia;

use App\Enums\Gerador\LoteStatus;
use App\Gerador\LotesLiberaveis;
use App\Models\Gerador\GeradorLote;

/** Spec 8.2 item 3: depois de H + atraso_min, loja ativa com lote da noite ainda não liberado */
final class LojasAtrasadas implements Verificacao
{
    /** Status de lote que já terminou: não está atrasado */
    private const FINAIS = [LoteStatus::LIBERADO, LoteStatus::SUBSTITUIDO, LoteStatus::SEM_ITENS];

    public function alertas(ContextoVigia $contexto): array
    {
        $agora = $contexto->agora;
        $atraso = (int) config('gerador.vigia.atraso_min');
        $alertas = [];

        foreach ($contexto->daNoite as $loja => $lotes) {
            $h = LotesLiberaveis::hojeAs($contexto->lojas->get($loja), $agora);
            $pendentes = $lotes->reject(fn (GeradorLote $l): bool => in_array($l->STATUS, self::FINAIS, true))->values();

            if ($pendentes->isEmpty() || $agora->lt($h->addMinutes($atraso))) {
                continue;
            }

            $alertas[] = new Alerta('gerador.vigia.loja_atrasada', [
                'loja' => $loja,
                'lote_id' => (int) $pendentes->first()->LOTE_ID,
                'lotes' => $pendentes->map(fn (GeradorLote $l): int => (int) $l->LOTE_ID)->all(),
                'hora_liberacao' => $h->format('H:i'),
                'minutos' => Minutos::entre($h, $agora),
            ]);
        }

        return $alertas;
    }
}
