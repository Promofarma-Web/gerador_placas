<?php

declare(strict_types=1);

namespace App\Gerador\Liberacao;

use App\Enums\Gerador\NotificacaoStatus;
use App\Enums\Gerador\NotificacaoTipo;
use App\Gerador\Envio\EnvioNotificacao;
use App\Gerador\Envio\RegistroRequisicao;
use App\Gerador\Montagem\MetricasMontagem;
use App\Gerador\Montagem\Montagem;
use App\Gerador\RegistrosNotificacao;
use App\Models\Gerador\GeradorNotificacao;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;

/**
 * Último passo da liberação de uma loja (spec 8.5): depois da montagem, marca VAZIA ou chama o
 * EnvioNotificacao; no retry, reenvia o que já está gravado sem remontar. Sempre registra a etapa no log.
 *
 * O envio roda fora de qualquer transação: um rollback depois do POST desfaria a reivindicação e abriria
 * espaço para envio duplicado.
 */
final readonly class ConclusaoLiberacao
{
    public function __construct(
        private EnvioNotificacao $envio,
        private RegistrosNotificacao $registros,
    ) {}

    /**
     * Fecha uma montagem nova: sem registros (tudo substituído ou sem itens) → VAZIA, senão envia.
     *
     * @param  int  $inicio  hrtime(true) do começo da liberação (antes da reserva)
     */
    public function concluir(GeradorNotificacao $n, Montagem $montagem, int $loja, int $inicio): void
    {
        if ($montagem->vazia()) {
            // Tudo substituído ou sem itens: nada a enviar
            GeradorNotificacao::query()
                ->whereKey($n->NOTIFICACAO_ID)
                ->where('STATUS', NotificacaoStatus::MONTANDO->value)
                ->update(['STATUS' => NotificacaoStatus::VAZIA->value]);
        } else {
            $this->enviar($n, $montagem->registros);
        }

        $this->registrar($n, $loja, $inicio, $montagem->metricas);
    }

    /** Reenvio sem remontar: os registros vêm do que já está gravado */
    public function reenviar(GeradorNotificacao $n, int $loja): void
    {
        $inicio = hrtime(true);
        $this->enviar($n, $this->registros->daNotificacao($n));
        $this->registrar($n, $loja, $inicio, MetricasMontagem::zeradas());
    }

    /** @param list<RegistroRequisicao> $registros */
    private function enviar(GeradorNotificacao $n, array $registros): void
    {
        if (DB::connection('sqlsrv_secondary')->transactionLevel() > 0) {
            throw new LogicException('EnvioNotificacao::enviar não pode rodar dentro de uma transação');
        }

        $this->envio->enviar($n, $registros, $n->TIPO === NotificacaoTipo::MANHA);
    }

    private function registrar(GeradorNotificacao $n, int $loja, int $inicio, MetricasMontagem $metricas): void
    {
        Log::info('gerador.etapa', [
            'etapa' => 'liberar',
            'notificacao_id' => $n->NOTIFICACAO_ID,
            'loja' => $loja,
            'ciclo_id' => $metricas->cicloId,
            'duracao_ms' => (int) ((hrtime(true) - $inicio) / 1_000_000),
            'imagens_cache' => $metricas->imagensCache,
            'imagens_api' => $metricas->imagensApi,
            'pdfs' => $metricas->pdfs,
            'status' => GeradorNotificacao::query()->whereKey($n->NOTIFICACAO_ID)->value('STATUS'),
        ]);
    }
}
