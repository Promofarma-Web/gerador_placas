<?php

declare(strict_types=1);

namespace App\Gerador\Vigia;

use App\Enums\Gerador\LoteStatus;
use App\Enums\Gerador\NotificacaoStatus;
use App\Gerador\DataSql;
use App\Models\Gerador\GeradorNotificacao;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Notificação ERRO que ninguém mais reenvia: tentativas esgotadas, ou sem lote PREPARADO reservado
 * (ex.: "Montagem interrompida com requisições gravadas e sem lote pendente; conferir" do LiberarLoja).
 * O despachante só retoma ERRO com tentativa sobrando e lote reservado; estas ficam caladas sem o alerta.
 */
final class NotificacaoErroEsgotada implements Verificacao
{
    public function alertas(ContextoVigia $contexto): array
    {
        return GeradorNotificacao::query()
            ->where('STATUS', NotificacaoStatus::ERRO->value)
            ->where('CRIADA_EM', '>=', DataSql::de($contexto->desde))
            ->where(fn ($q) => $q->where('TENTATIVAS', '>=', (int) config('gerador.tentativas_max'))
                ->orWhereNotExists(fn (Builder $q) => $q->select(DB::raw(1))
                    ->from('GERADOR_LOTES')
                    ->whereColumn('GERADOR_LOTES.NOTIFICACAO_ID', 'GERADOR_NOTIFICACOES.NOTIFICACAO_ID')
                    ->where('GERADOR_LOTES.STATUS', LoteStatus::PREPARADO->value)))
            ->orderBy('NOTIFICACAO_ID')
            ->get(['NOTIFICACAO_ID', 'LOJA', 'TIPO', 'TENTATIVAS', 'CRIADA_EM', 'ERRO_MSG'])
            ->map(fn (GeradorNotificacao $n): Alerta => new Alerta('gerador.vigia.notificacao_erro_esgotada', [
                'loja' => (int) $n->LOJA,
                'notificacao_id' => (int) $n->NOTIFICACAO_ID,
                'tipo' => $n->TIPO?->value,
                'tentativas' => (int) $n->TENTATIVAS,
                'erro' => mb_substr((string) $n->ERRO_MSG, 0, 300),
                'minutos' => Minutos::entre($n->CRIADA_EM, $contexto->agora),
            ]))
            ->all();
    }
}
