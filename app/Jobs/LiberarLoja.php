<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\Gerador\LoteStatus;
use App\Enums\Gerador\NotificacaoStatus;
use App\Enums\Gerador\NotificacaoTipo;
use App\Gerador\EnvioNotificacao;
use App\Gerador\MontadorLoja;
use App\Gerador\RegistrosNotificacao;
use App\Models\Gerador\GeradorNotificacao;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;
use Throwable;

/**
 * Libera os lotes preparados de uma loja (spec 8.5): reservar → montar → EnvioNotificacao::enviar.
 *
 * O envio é sempre do EnvioNotificacao (trava dupla e reivindicação atômica), chamado fora de qualquer
 * transação: um rollback depois do POST desfaria a reivindicação e abriria espaço para envio duplicado.
 *
 * No início, retoma o que uma execução anterior deixou pela metade, sem nunca remontar o que já tem
 * requisições gravadas: MONTANDO/ERRO com requisições → só reenvia (ERRO até gerador.tentativas_max);
 * MONTANDO sem requisições (worker morto na montagem) → desfaz a reserva. ENVIO_INCERTO nunca é tocada.
 */
class LiberarLoja implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public int $tries;

    public int $timeout;

    public bool $failOnTimeout = true;

    public function __construct(public int $loja)
    {
        $this->tries = (int) config('gerador.tentativas_max');
        $this->timeout = (int) config('gerador.job_timeout');
        $this->onQueue('liberar');
    }

    /** Um job por loja na fila (lock em cache no banco) */
    public function uniqueId(): string
    {
        return (string) $this->loja;
    }

    /** @return int[] */
    public function backoff(): array
    {
        return config('gerador.backoff');
    }

    public function handle(MontadorLoja $montador, EnvioNotificacao $envio, RegistrosNotificacao $registros): void
    {
        $this->retomar($montador, $envio, $registros);

        $inicio = hrtime(true);
        $n = $montador->reservar($this->loja, CarbonImmutable::now());

        if ($n === null) {
            return;
        }

        try {
            $montagem = $montador->montar($n);
        } catch (Throwable $e) {
            // Falha antes do envio: os lotes voltam para a fila e a notificação fica ERRO; a fila tenta de novo
            $montador->desfazer($n, $e);

            throw $e;
        }

        if ($montagem['registros'] === []) {
            // Tudo substituído ou sem itens: nada a enviar
            GeradorNotificacao::query()
                ->whereKey($n->NOTIFICACAO_ID)
                ->where('STATUS', NotificacaoStatus::MONTANDO->value)
                ->update(['STATUS' => NotificacaoStatus::VAZIA->value]);
        } else {
            $this->enviar($envio, $n, $montagem['registros']);
        }

        $this->registrar($n, $inicio, $montagem['metricas']);
    }

    private function retomar(MontadorLoja $montador, EnvioNotificacao $envio, RegistrosNotificacao $registros): void
    {
        $pendentes = GeradorNotificacao::query()
            ->where('LOJA', $this->loja)
            ->whereIn('STATUS', [NotificacaoStatus::MONTANDO->value, NotificacaoStatus::ERRO->value])
            ->whereExists(fn ($q) => $q->select(DB::raw(1))
                ->from('GERADOR_LOTES')
                ->whereColumn('GERADOR_LOTES.NOTIFICACAO_ID', 'GERADOR_NOTIFICACOES.NOTIFICACAO_ID')
                ->where('GERADOR_LOTES.STATUS', LoteStatus::PREPARADO->value))
            ->orderBy('NOTIFICACAO_ID')
            ->get();

        foreach ($pendentes as $n) {
            if (! $montador->montada($n)) {
                if ($n->STATUS === NotificacaoStatus::MONTANDO) {
                    $montador->desfazer($n, 'Montagem interrompida antes de gravar as requisições');
                }

                continue;
            }

            if ($n->STATUS === NotificacaoStatus::ERRO && (int) $n->TENTATIVAS >= $this->tries) {
                Log::warning('gerador.liberar.tentativas_esgotadas', ['notificacao_id' => $n->NOTIFICACAO_ID, 'loja' => $this->loja]);

                continue;
            }

            // Reenvio sem remontar: os registros vêm do que já está gravado
            $inicio = hrtime(true);
            $this->enviar($envio, $n, $registros->daNotificacao($n));
            $this->registrar($n, $inicio, ['imagens_cache' => 0, 'imagens_api' => 0, 'pdfs' => 0, 'ciclo_id' => null]);
        }
    }

    private function enviar(EnvioNotificacao $envio, GeradorNotificacao $n, array $registros): void
    {
        if (DB::connection('sqlsrv_secondary')->transactionLevel() > 0) {
            throw new LogicException('EnvioNotificacao::enviar não pode rodar dentro de uma transação');
        }

        $envio->enviar($n, $registros, $n->TIPO === NotificacaoTipo::MANHA);
    }

    private function registrar(GeradorNotificacao $n, int $inicio, array $metricas): void
    {
        Log::info('gerador.etapa', [
            'etapa' => 'liberar',
            'notificacao_id' => $n->NOTIFICACAO_ID,
            'loja' => $this->loja,
            'ciclo_id' => $metricas['ciclo_id'],
            'duracao_ms' => (int) ((hrtime(true) - $inicio) / 1_000_000),
            'imagens_cache' => $metricas['imagens_cache'],
            'imagens_api' => $metricas['imagens_api'],
            'pdfs' => $metricas['pdfs'],
            'status' => GeradorNotificacao::query()->whereKey($n->NOTIFICACAO_ID)->value('STATUS'),
        ]);
    }
}
