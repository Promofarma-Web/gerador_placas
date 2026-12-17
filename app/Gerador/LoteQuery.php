<?php

declare(strict_types=1);

namespace App\Gerador;

use App\Enums\TypePages;
use App\Models\Gerador\GeradorLote;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Lê as linhas de um lote do ERP numa loja (ETIQUETA_PLACAS_RESULTADO), já normalizadas */
class LoteQuery
{
    /** Tamanho do bloco do WHERE IN (sobrescrito nos testes) */
    protected const BLOCO = SqlServer::MAX_PARAMETROS_POR_BLOCO;

    public function linhas(GeradorLote $lote): Collection
    {
        return $this->linhasDeVarios(collect([$lote]));
    }

    /** Lotes da mesma loja (a da primeira): uma consulta por bloco de ids */
    public function linhasDeVarios(Collection $lotes): Collection
    {
        if ($lotes->isEmpty()) {
            return collect();
        }

        $loja = $lotes->first()->LOJA;
        $linhas = collect();

        foreach ($lotes->pluck('LOTE_ERP')->unique()->values()->chunk(static::BLOCO) as $bloco) {
            $encontradas = DB::connection('sqlsrv')
                ->table('ETIQUETA_PLACAS_RESULTADO')
                ->select(LinhaResultado::COLUNAS)
                ->whereIn('IMPRESSAO_ETIQUETA_PLACA', $bloco->all())
                ->where('LOJA', $loja)
                ->where('PROCFIT_TIPO', '<>', TypePages::PRODUTOS_PV->value)
                ->whereNotNull('ID_TEMPLATE')
                ->get()
                ->map(fn (object $linha): object => LinhaResultado::normalizar($linha));

            $linhas = $linhas->concat($encontradas);
        }

        return $linhas->values();
    }

    /** Menor DATA_INICIAL entre promoções e Promoclube; só gôndola (ou sem data) libera na publicação */
    public function liberarAPartir(Collection $linhas, CarbonImmutable $publicadoEm): CarbonImmutable
    {
        $datas = $linhas
            ->filter(fn (object $linha): bool => $linha->PROCFIT_TIPO !== TypePages::ETIQUETAS_GONDULA->value
                && ($linha->DATA_INICIAL ?? null) !== null)
            ->map(fn (object $linha): CarbonImmutable => CarbonImmutable::parse($linha->DATA_INICIAL));

        return $datas->isEmpty() ? $publicadoEm : $datas->min();
    }
}
