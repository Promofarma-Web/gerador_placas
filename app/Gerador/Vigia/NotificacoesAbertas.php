<?php

declare(strict_types=1);

namespace App\Gerador\Vigia;

use App\Enums\Gerador\LoteStatus;
use App\Enums\Gerador\Modo;
use App\Enums\Gerador\NotificacaoStatus;
use App\Gerador\DataSql;
use App\Jobs\LiberarLoja;
use App\Models\Gerador\GeradorNotificacao;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** ENVIO_INCERTO, MONTANDO de execução morta e SOMBRA em modo PRODUCAO com lote parado */
final class NotificacoesAbertas implements Verificacao
{
    public function alertas(ContextoVigia $contexto): array
    {
        $morta = $contexto->agora->subSeconds((int) config('gerador.job_timeout') + LiberarLoja::FOLGA_SEGUNDOS);

        return GeradorNotificacao::query()
            ->where('CRIADA_EM', '>=', DataSql::de($contexto->desde))
            ->where(fn ($q) => $q
                ->where('STATUS', NotificacaoStatus::ENVIO_INCERTO->value)
                ->orWhere(fn ($q) => $q->where('STATUS', NotificacaoStatus::MONTANDO->value)->where('CRIADA_EM', '<', DataSql::de($morta)))
                ->orWhere(fn ($q) => $q->where('STATUS', NotificacaoStatus::SOMBRA->value)
                    ->where('MODO', Modo::PRODUCAO->value)
                    ->whereExists(fn (Builder $q) => $q->select(DB::raw(1))
                        ->from('GERADOR_LOTES')
                        ->whereColumn('GERADOR_LOTES.NOTIFICACAO_ID', 'GERADOR_NOTIFICACOES.NOTIFICACAO_ID')
                        ->where('GERADOR_LOTES.STATUS', LoteStatus::PREPARADO->value))))
            ->orderBy('NOTIFICACAO_ID')
            ->get(['NOTIFICACAO_ID', 'LOJA', 'STATUS', 'TIPO', 'CRIADA_EM', 'ERRO_MSG'])
            ->map(fn (GeradorNotificacao $n): Alerta => new Alerta(self::situacao($n->STATUS), [
                'loja' => (int) $n->LOJA,
                'notificacao_id' => (int) $n->NOTIFICACAO_ID,
                'tipo' => $n->TIPO?->value,
                'erro' => mb_substr((string) $n->ERRO_MSG, 0, 300),
                'minutos' => Minutos::entre($n->CRIADA_EM, $contexto->agora),
            ]))
            ->all();
    }

    private static function situacao(?NotificacaoStatus $status): string
    {
        return match ($status) {
            NotificacaoStatus::ENVIO_INCERTO => 'gerador.vigia.envio_incerto',
            NotificacaoStatus::MONTANDO => 'gerador.vigia.montando_parada',
            default => 'gerador.vigia.bloqueado_notificar_lojas',
        };
    }
}
