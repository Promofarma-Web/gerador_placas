<?php

declare(strict_types=1);

namespace App\Gerador\Montagem;

use App\Gerador\Consolidador;
use App\Gerador\LoteQuery;
use App\Gerador\PayloadBuilder;
use App\Models\Gerador\GeradorLote;
use App\Models\Gerador\GeradorNotificacao;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Lê as linhas dos lotes reservados, consolida (Consolidador, com a gôndola vigente da loja) e separa o que
 * vira requisição (um grupo por PDF) dos lotes que saem da fila sem PDF (SUBSTITUIDO e SEM_ITENS). Só leitura.
 */
final readonly class PlanejadorMontagem
{
    public function __construct(
        private LoteQuery $query,
        private Consolidador $consolidador,
        private PayloadBuilder $builder,
        private GondolaVigente $gondolaVigente,
    ) {}

    /** @param  Collection<int, GeradorLote>  $lotes  os lotes PREPARADO da notificação, por LOTE_ID */
    public function planejar(GeradorNotificacao $n, Collection $lotes): PlanoMontagem
    {
        $linhas = $this->linhasComLote($lotes);
        $consolidacao = $this->consolidador->consolidar($linhas, $this->gondolaVigente->daLoja((int) $n->LOJA, $linhas), CarbonImmutable::now());

        $comLinhas = $linhas->pluck('LOTE_ID')->unique()->flip();
        $semItens = $lotes->reject(fn (GeradorLote $l): bool => $comLinhas->has((int) $l->LOTE_ID))->map(fn (GeradorLote $l): int => (int) $l->LOTE_ID)->values()->all();
        $substituidos = $consolidacao->lotesSubstituidos($lotes->filter(fn (GeradorLote $l): bool => $comLinhas->has((int) $l->LOTE_ID))->values());

        $grupos = $this->builder->grupos($consolidacao->linhas)
            ->values()
            ->map(fn (Collection $grupo, int $i): GrupoRequisicao => new GrupoRequisicao($i, $grupo, $this->builder->payload($grupo)))
            ->all();

        return new PlanoMontagem($n, $grupos, $substituidos, $semItens);
    }

    /**
     * Linhas dos lotes, cada uma com o LOTE_ID de GERADOR_LOTES. Dois lotes com o mesmo LOTE_ERP
     * (origens diferentes) leem as mesmas linhas: elas ficam com o lote de menor LOTE_ID.
     */
    private function linhasComLote(Collection $lotes): Collection
    {
        $porErp = [];
        foreach ($lotes as $lote) {
            $porErp[$this->erp($lote->LOTE_ERP)] ??= (int) $lote->LOTE_ID;
        }

        return $this->query->linhasDeVarios($lotes)
            ->map(function (object $linha) use ($porErp): object {
                $linha->LOTE_ID = $porErp[$this->erp($linha->IMPRESSAO_ETIQUETA_PLACA)] ?? null;

                return $linha;
            })
            ->filter(fn (object $linha): bool => $linha->LOTE_ID !== null)
            ->sortBy(fn (object $linha): string => sprintf('%012d%015d', $linha->LOTE_ID, (int) $linha->ID))
            ->values();
    }

    /** LOTE_ERP / IMPRESSAO_ETIQUETA_PLACA (numeric(15,0)) como texto sem casas decimais */
    private function erp(mixed $valor): string
    {
        return sprintf('%.0f', (float) $valor);
    }
}
