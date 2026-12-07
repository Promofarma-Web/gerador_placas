<?php

namespace App\Query;

use App\Enums\TypePages as TypePagesEnum;
use App\Models\DailyProductsControl;
use App\Models\RequestGeneratorImageProduct;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

class DailyProductsQuery
{
    /** Janela de análise: só produtos e requisições dos últimos N dias, para não carregar o histórico inteiro */
    private const DIAS_ANALISE = 30;

    /** Abaixo do limite de 2100 parâmetros do SQL Server */
    private const BLOCO_IDS = 2000;

    /** $todos = true ignora os produtos já gerados e devolve todos os das lojas */
    public static function getDailyProducts(array $lojas, bool $todos = false)
    {
        $produtos = self::elegiveis()
            ->whereIn('loja', $lojas)
            ->get();

        if (! $todos) {
            $idsGerados = self::idsGerados($produtos->pluck('ID')->all());
            $produtos = $produtos->reject(fn($item) => isset($idsGerados[$item->ID]))->values();
        }

        return $produtos
            ->map(function ($item) {
                $item->TIPO_TEMPLATE = match (true) {
                    in_array((int) $item->ID_TEMPLATE, [91, 92, 93]) => 1,
                    in_array((int) $item->ID_TEMPLATE, [94, 95]) => 3,
                    default => 2,
                };

                /** Valor da tabela antes da troca abaixo, usado no Por_2 do Promoclube */
                $item->PRECO_PROMOCAO_ORIGINAL = $item->PRECO_PROMOCAO;

                $item->PRECO_PROMOCAO = TypePagesEnum::precoPromocao(
                    $item->PROCFIT_TIPO,
                    $item->PRECO_PROMOCAO,
                    $item->PRECO_VENDA,
                    $item->PRECO_MAXIMO,
                    $item->SUBTITULO_2,
                );

                if ($item->DATA_FINAL == null) {
                    $item->DATA_FINAL = $item->DATA_VALIDADE_PRODUTO;
                }

                return $item;
            });
    }

    /** Lojas com produtos elegíveis hoje, para o products:recover sem --loja */
    public static function getStores(): array
    {
        return self::elegiveis()
            ->distinct()
            ->orderBy('LOJA')
            ->pluck('LOJA')
            ->map(fn($loja): int => (int) $loja)
            ->all();
    }

    /**
     * IDs (como chaves) dos produtos informados que já foram gerados na janela de análise.
     * Consulta só os IDs da lista, em blocos: o SQL Server aceita no máximo 2100 parâmetros.
     *
     * @return array<int|string, int>
     */
    private static function idsGerados(array $ids): array
    {
        $gerados = [];

        foreach (array_chunk($ids, self::BLOCO_IDS) as $bloco) {
            RequestGeneratorImageProduct::query()
                ->whereIn('ETIQUETA_PLACAS_RESULTADO_ID', $bloco)
                ->whereHas('tableMaster', fn($query) => $query
                    ->where('DATA_REQUISICAO', '>=', self::inicioAnalise()->format('Ymd')))
                ->distinct()
                ->pluck('ETIQUETA_PLACAS_RESULTADO_ID')
                ->each(function ($id) use (&$gerados) {
                    $gerados[$id] = 1;
                });
        }

        return $gerados;
    }

    /** Produtos da ETIQUETA_PLACAS_RESULTADO_CONTROLE que podem virar placa hoje: promoções vigentes e etiquetas de gôndola (que não têm vigência) */
    private static function elegiveis(): Builder
    {
        return DailyProductsControl::query()
            ->whereNotNull('ID_TEMPLATE')
            ->whereNotNull('LOJA')
            /** Formato Ymd: o login do SQL Server está em português e lê 'Y-m-d' em datetime como ano-dia-mês */
            ->where('CRIADO_EM', '>=', self::inicioAnalise()->format('Ymd'))
            ->where('PROCFIT_TIPO', '!=', TypePagesEnum::PRODUTOS_PV->value)
            /** Mesma regra da USP_PROMOCOES_CONSULTA_PRODUTO: promoção vigente hoje, exceto ETIQUETAS_GONDULA */
            ->where(function ($query) {
                $query->where('PROCFIT_TIPO', TypePagesEnum::ETIQUETAS_GONDULA->value)
                    ->orWhere(function ($query) {
                        $query->whereNotNull('DATA_INICIAL')
                            ->whereNotNull('DATA_FINAL')
                            ->whereDate('DATA_INICIAL', '<=', today())
                            ->whereDate('DATA_FINAL', '>=', today());
                    });
            });
    }

    private static function inicioAnalise(): Carbon
    {
        return today()->subDays(self::DIAS_ANALISE);
    }
}
