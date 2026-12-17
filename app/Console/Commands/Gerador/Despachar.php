<?php

declare(strict_types=1);

namespace App\Console\Commands\Gerador;

use App\Gerador\Despacho\Despachante;
use Illuminate\Console\Command;

/**
 * Despachante da fila (spec 8.2, itens 1 e 2), agendado a cada minuto sem sobreposição.
 * A regra está em App\Gerador\Despacho; não envia nada: quem envia é o LiberarLoja, pelo EnvioNotificacao.
 */
class Despachar extends Command
{
    protected $signature = 'gerador:despachar';

    protected $description = 'Marca lotes para preparação, despacha PrepararLote e LiberarLoja e encerra os lotes de lojas inativas';

    public function handle(Despachante $despachante): int
    {
        $r = $despachante->despachar();

        $this->info("Lotes de lojas inativas: {$r->inativas}; preparação: {$r->preparar}; liberação: {$r->liberar}");

        return self::SUCCESS;
    }
}
