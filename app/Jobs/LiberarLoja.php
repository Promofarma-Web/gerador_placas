<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Gerador\Liberacao\ConclusaoLiberacao;
use App\Gerador\Liberacao\RetomadaLiberacao;
use App\Gerador\MontadorLoja;
use App\Gerador\Reserva\ReservaLotes;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Throwable;

/**
 * Libera os lotes preparados de uma loja (spec 8.5). Só orquestra, na ordem:
 *
 * 1. RetomadaLiberacao: o que uma execução anterior deixou pela metade (reenvia ou desfaz; nunca remonta);
 * 2. ReservaLotes::reservar: notificação MONTANDO com os lotes liberáveis;
 * 3. MontadorLoja::montar (se falhar, ReservaLotes::desfazer devolve os lotes e a fila tenta de novo);
 * 4. ConclusaoLiberacao: VAZIA ou EnvioNotificacao::enviar, fora de qualquer transação, e o log da etapa.
 *
 * O envio é sempre do EnvioNotificacao (trava dupla e reivindicação atômica).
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
    public const FOLGA_SEGUNDOS = RetomadaLiberacao::FOLGA_SEGUNDOS;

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

    public function handle(
        RetomadaLiberacao $retomada,
        ReservaLotes $reserva,
        MontadorLoja $montador,
        ConclusaoLiberacao $conclusao,
    ): void {
        if (! $retomada->retomar($this->loja, $this->tries)) {
            return;
        }

        $inicio = hrtime(true);
        $n = $reserva->reservar($this->loja, CarbonImmutable::now());

        if ($n === null) {
            return;
        }

        try {
            $montagem = $montador->montar($n);
        } catch (Throwable $e) {
            // Falha antes do envio: os lotes voltam para a fila e a notificação fica DESFEITA; a fila tenta de novo
            $reserva->desfazer($n, $e);

            throw $e;
        }

        $conclusao->concluir($n, $montagem, $this->loja, $inicio);
    }
}
