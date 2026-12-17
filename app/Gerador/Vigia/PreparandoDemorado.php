<?php

declare(strict_types=1);

namespace App\Gerador\Vigia;

use App\Enums\Gerador\LoteStatus;
use App\Gerador\DataSql;
use App\Models\Gerador\GeradorLote;

/**
 * Lote PREPARANDO há mais de preparando_min. Não há coluna com o início da preparação:
 * a referência é PUBLICADO_EM (o despachante marca PREPARANDO no minuto seguinte à publicação).
 */
final class PreparandoDemorado implements Verificacao
{
    public function alertas(ContextoVigia $contexto): array
    {
        $limite = $contexto->agora->subMinutes((int) config('gerador.vigia.preparando_min'));

        return GeradorLote::query()
            ->where('STATUS', LoteStatus::PREPARANDO->value)
            ->where('PUBLICADO_EM', '<', DataSql::de($limite))
            ->orderBy('LOTE_ID')
            ->get(['LOTE_ID', 'LOJA', 'PUBLICADO_EM', 'TENTATIVAS'])
            ->map(fn (GeradorLote $l): Alerta => new Alerta('gerador.vigia.preparando_demorado', [
                'loja' => (int) $l->LOJA,
                'lote_id' => (int) $l->LOTE_ID,
                'tentativas' => (int) $l->TENTATIVAS,
                'minutos' => Minutos::entre($l->PUBLICADO_EM, $contexto->agora),
            ]))
            ->all();
    }
}
