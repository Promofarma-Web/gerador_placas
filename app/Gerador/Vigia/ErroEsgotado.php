<?php

declare(strict_types=1);

namespace App\Gerador\Vigia;

use App\Enums\Gerador\LoteStatus;
use App\Gerador\DataSql;
use App\Models\Gerador\GeradorLote;

/** Lote ERRO sem tentativa sobrando (o despachante não tenta mais) */
final class ErroEsgotado implements Verificacao
{
    public function alertas(ContextoVigia $contexto): array
    {
        return GeradorLote::query()
            ->where('STATUS', LoteStatus::ERRO->value)
            ->where('TENTATIVAS', '>=', (int) config('gerador.tentativas_max'))
            ->where('PUBLICADO_EM', '>=', DataSql::de($contexto->desde))
            ->orderBy('LOTE_ID')
            ->get(['LOTE_ID', 'LOJA', 'PUBLICADO_EM', 'ERRO_MSG'])
            ->map(fn (GeradorLote $l): Alerta => new Alerta('gerador.vigia.erro_esgotado', [
                'loja' => (int) $l->LOJA,
                'lote_id' => (int) $l->LOTE_ID,
                'erro' => mb_substr((string) $l->ERRO_MSG, 0, 300),
                'minutos' => Minutos::entre($l->PUBLICADO_EM, $contexto->agora),
            ]))
            ->all();
    }
}
