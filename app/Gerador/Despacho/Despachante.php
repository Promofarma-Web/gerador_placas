<?php

declare(strict_types=1);

namespace App\Gerador\Despacho;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/**
 * Despachante da fila (spec 8.2, itens 1 e 2), agendado a cada minuto sem sobreposição.
 *
 * Não envia nada nem chama o serviço de notificação: só muda status com UPDATE condicional e põe jobs
 * na fila. Quem envia é o LiberarLoja, pelo EnvioNotificacao (trava dupla).
 */
final readonly class Despachante
{
    public function __construct(
        private EncerramentoLojasInativas $encerramento,
        private DespachoPreparacao $preparacao,
        private DespachoLiberacao $liberacao,
    ) {}

    public function despachar(): ResultadoDespacho
    {
        $inativas = $this->encerramento->encerrar();
        $preparar = $this->preparacao->despachar();
        // O instante da liberação é lido depois das duas etapas anteriores, como sempre foi
        $liberar = $this->liberacao->despachar(CarbonImmutable::now());

        Log::info('gerador.despachar', ['inativas' => $inativas, 'preparar' => $preparar, 'liberar' => $liberar]);

        return new ResultadoDespacho($inativas, $preparar, $liberar);
    }
}
