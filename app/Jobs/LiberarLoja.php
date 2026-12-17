<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\Gerador\LoteStatus;
use App\Enums\Gerador\NotificacaoStatus;
use App\Enums\Gerador\NotificacaoTipo;
use App\Gerador\EnvioNotificacao;
use App\Gerador\MontadorLoja;
use App\Gerador\RegistrosNotificacao;
use App\Models\Gerador\GeradorLote;
use App\Models\Gerador\GeradorNotificacao;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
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
 * MONTANDO sem requisições (worker morto na montagem) → desfaz a reserva (DESFEITA). ENVIO_INCERTO e DESFEITA nunca
 * são tocadas; ERRO é só a recusa definitiva do serviço (4xx), reenviável; 5xx fica ENVIO_INCERTO.
 */
class LiberarLoja implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries;

    public int $timeout;

    public bool $failOnTimeout = true;

    /** Segundos de lock do ShouldBeUnique: todas as tentativas com suas esperas */
    public int $uniqueFor;

    /** Margem sobre o job_timeout para dar um worker como morto */
    public const FOLGA_SEGUNDOS = 120;

    public function __construct(public int $loja)
    {
        $this->tries = (int) config('gerador.tentativas_max');
        $this->timeout = (int) config('gerador.job_timeout');
        $this->uniqueFor = $this->timeout * $this->tries + (int) array_sum((array) config('gerador.backoff'));
        $this->onQueue('liberar');
    }

    /**
     * Uma execução por loja de cada vez, mesmo se a fila reentregar o job ainda em execução.
     * dontRelease: a cópia repetida é descartada (não gasta tentativa nem volta para a fila); o
     * agendador despacha de novo no minuto seguinte se ainda houver lote liberável.
     * expireAfter cobre o timeout com folga, para o lock de um worker morto não durar para sempre.
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping((string) $this->loja))
                ->expireAfter($this->timeout + self::FOLGA_SEGUNDOS)
                ->dontRelease(),
        ];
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
        if (! $this->retomar($montador, $envio, $registros)) {
            return;
        }

        $inicio = hrtime(true);
        $n = $montador->reservar($this->loja, CarbonImmutable::now());

        if ($n === null) {
            return;
        }

        try {
            $montagem = $montador->montar($n);
        } catch (Throwable $e) {
            // Falha antes do envio: os lotes voltam para a fila e a notificação fica DESFEITA; a fila tenta de novo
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

    /**
     * Retoma o que uma execução anterior deixou pela metade. Devolve false quando outra execução desta
     * loja pode estar viva (MONTANDO mais nova que job_timeout + 120 s): aí não mexe em nada.
     * A fila database reentrega um job ainda em execução depois do retry_after; desfazer a montagem
     * de um worker vivo abriria espaço para dois envios.
     */
    private function retomar(MontadorLoja $montador, EnvioNotificacao $envio, RegistrosNotificacao $registros): bool
    {
        $limite = CarbonImmutable::now()->subSeconds((int) config('gerador.job_timeout') + self::FOLGA_SEGUNDOS);

        $abertas = GeradorNotificacao::query()
            ->where('LOJA', $this->loja)
            // Toda MONTANDO; ERRO (recusa do serviço) só com lote ainda reservado; DESFEITA nunca volta
            ->where(fn ($q) => $q->where('STATUS', NotificacaoStatus::MONTANDO->value)
                ->orWhere(fn ($q) => $q->where('STATUS', NotificacaoStatus::ERRO->value)
                    ->whereExists(fn ($q) => $q->select(DB::raw(1))
                        ->from('GERADOR_LOTES')
                        ->whereColumn('GERADOR_LOTES.NOTIFICACAO_ID', 'GERADOR_NOTIFICACOES.NOTIFICACAO_ID')
                        ->where('GERADOR_LOTES.STATUS', LoteStatus::PREPARADO->value))))
            ->orderBy('NOTIFICACAO_ID')
            ->get();

        $recente = $abertas->first(fn (GeradorNotificacao $n): bool => $n->STATUS === NotificacaoStatus::MONTANDO
            && ($n->CRIADA_EM === null || $n->CRIADA_EM->greaterThanOrEqualTo($limite)));

        if ($recente !== null) {
            Log::info('gerador.liberar.em_andamento', ['notificacao_id' => $recente->NOTIFICACAO_ID, 'loja' => $this->loja]);

            return false;
        }

        $comLotes = GeradorLote::query()
            ->whereIn('NOTIFICACAO_ID', $abertas->pluck('NOTIFICACAO_ID')->all() ?: [0])
            ->where('STATUS', LoteStatus::PREPARADO->value)
            ->distinct()
            ->pluck('NOTIFICACAO_ID')
            ->map(fn ($id): int => (int) $id)
            ->flip();

        foreach ($abertas as $n) {
            $montada = $montador->montada($n);

            if (! $comLotes->has((int) $n->NOTIFICACAO_ID)) {
                // MONTANDO de execução morta sem lote pendente: não pode ficar MONTANDO para sempre
                if ($n->STATUS === NotificacaoStatus::MONTANDO) {
                    GeradorNotificacao::query()
                        ->whereKey($n->NOTIFICACAO_ID)
                        ->where('STATUS', NotificacaoStatus::MONTANDO->value)
                        ->update($montada
                            ? ['STATUS' => NotificacaoStatus::ERRO->value, 'ERRO_MSG' => 'Montagem interrompida com requisições gravadas e sem lote pendente; conferir']
                            : ['STATUS' => NotificacaoStatus::VAZIA->value, 'ERRO_MSG' => 'Montagem interrompida sem lote pendente']);
                }

                continue;
            }

            if (! $montada) {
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

        return true;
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
