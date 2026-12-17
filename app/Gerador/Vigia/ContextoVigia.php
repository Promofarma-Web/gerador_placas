<?php

declare(strict_types=1);

namespace App\Gerador\Vigia;

use App\Models\Gerador\GeradorLote;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/** O que uma rodada do vigia lê uma vez e todas as verificações compartilham */
final readonly class ContextoVigia
{
    /**
     * @param  CarbonImmutable  $desde  alertas sobre notificações e ERRO só olham a partir daqui
     * @param  Collection<int, string>  $lojas  lojas ativas: LOJA => H já validado (LotesLiberaveis::horaValida)
     * @param  Collection<int, Collection<int, GeradorLote>>  $daNoite  lotes da noite por loja (LotesDaNoite)
     */
    public function __construct(
        public CarbonImmutable $agora,
        public CarbonImmutable $desde,
        public Collection $lojas,
        public Collection $daNoite,
    ) {}
}
