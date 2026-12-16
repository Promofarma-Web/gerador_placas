<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\Gerador\LoteStatus;
use App\Gerador\LoteQuery;
use App\Gerador\PayloadBuilder;
use App\Models\Gerador\GeradorLote;
use App\Services\TemplatePlacas\GenerateImage;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Aquece o cache de imagens de um lote do ERP numa loja.
 * Só segue se o lote estiver PREPARANDO (a transição vem de quem despacha, com UPDATE atômico).
 * Nunca grava REQUISICOES_* e nunca notifica.
 */
class PrepararLote implements ShouldQueue
{
    use Queueable;

    public int $tries;

    public int $timeout;

    /** Estourou o tempo: a fila marca como falho e chama failed() */
    public bool $failOnTimeout = true;

    public function __construct(public int $loteId)
    {
        $this->tries = (int) config('gerador.tentativas_max');
        $this->timeout = (int) config('gerador.job_timeout');
        $this->onQueue('preparar');
    }

    /** @return int[] */
    public function backoff(): array
    {
        return config('gerador.backoff');
    }

    public function handle(LoteQuery $query, PayloadBuilder $builder, GenerateImage $imagens): void
    {
        $lote = GeradorLote::find($this->loteId);

        if ($lote === null || $lote->STATUS !== LoteStatus::PREPARANDO) {
            return;
        }

        $inicio = hrtime(true);

        try {
            $linhas = $query->linhas($lote);

            if ($linhas->isEmpty()) {
                $lote->update(['STATUS' => LoteStatus::SEM_ITENS, 'ERRO_MSG' => null]);
                $this->registrar($lote, $inicio, 0, 0);

                return;
            }

            $payloads = $builder->grupos($linhas)
                ->map(fn ($grupo) => $builder->payload($grupo))
                ->values()
                ->all();

            $resultado = $imagens->aquecer($payloads);

            if ($resultado['failed'] > 0) {
                $chave = array_key_first($resultado['falhas']);

                throw new RuntimeException(sprintf(
                    '%d imagem(ns) falharam (ex.: %s): %s',
                    $resultado['failed'],
                    $chave,
                    $resultado['falhas'][$chave],
                ));
            }

            $lote->update([
                'STATUS' => LoteStatus::PREPARADO,
                'PREPARADO_EM' => now(),
                // Orçamento próprio para a liberação: as tentativas da preparação não contam lá
                'TENTATIVAS' => 0,
                'LIBERAR_A_PARTIR' => $query->liberarAPartir($linhas, CarbonImmutable::parse($lote->PUBLICADO_EM ?? now()))->toDateString(),
                'ERRO_MSG' => null,
            ]);

            $this->registrar($lote, $inicio, $resultado['cached'], $resultado['downloaded']);
        } catch (Throwable $e) {
            /** O contador da fila é quem manda; TENTATIVAS é só informativo */
            $ultima = $this->attempts() >= $this->tries;

            try {
                $lote->update([
                    'STATUS' => $ultima ? LoteStatus::ERRO : LoteStatus::PREPARANDO,
                    'ERRO_MSG' => mb_substr($e->getMessage(), 0, 1000),
                    'TENTATIVAS' => (int) $lote->TENTATIVAS + 1,
                ]);
            } catch (Throwable $falhaAoGravar) {
                report($e);

                throw $falhaAoGravar;
            }

            /** Última tentativa: fica ERRO e termina sem relançar; antes disso relança para a fila repetir */
            if (! $ultima) {
                throw $e;
            }
        }
    }

    /** Falha que o catch não pega (timeout, kill, falta de memória): tira o lote de PREPARANDO */
    public function failed(?Throwable $e): void
    {
        $lote = GeradorLote::find($this->loteId);

        if ($lote === null || $lote->STATUS !== LoteStatus::PREPARANDO) {
            return;
        }

        $lote->update([
            'STATUS' => LoteStatus::ERRO,
            'ERRO_MSG' => mb_substr($e?->getMessage() ?? 'job falhou sem exceção', 0, 1000),
            'TENTATIVAS' => (int) $lote->TENTATIVAS + 1,
        ]);
    }

    private function registrar(GeradorLote $lote, int $inicio, int $cache, int $api): void
    {
        Log::info('gerador.etapa', [
            'etapa' => 'preparar',
            'lote_id' => $lote->LOTE_ID,
            'loja' => $lote->LOJA,
            'ciclo_id' => $lote->CICLO_ID,
            'duracao_ms' => (int) ((hrtime(true) - $inicio) / 1_000_000),
            'imagens_cache' => $cache,
            'imagens_api' => $api,
            'pdfs' => 0,
        ]);
    }
}
