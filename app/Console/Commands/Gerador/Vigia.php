<?php

declare(strict_types=1);

namespace App\Console\Commands\Gerador;

use App\Gerador\Vigia\Vigilancia;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Vigia (spec 8.2, item 3), a cada 5 min: alertas da fila no log e o resumo da manhã.
 * A regra está em App\Gerador\Vigia (uma classe por verificação, orquestradas pela Vigilancia).
 */
class Vigia extends Command
{
    protected $signature = 'gerador:vigia';

    protected $description = 'Registra no log os alertas da fila do gerador e o resumo da manhã';

    public function handle(Vigilancia $vigilancia): int
    {
        $alertas = $vigilancia->rodar(CarbonImmutable::now());

        $this->info("Alertas: {$alertas}");

        return self::SUCCESS;
    }
}
