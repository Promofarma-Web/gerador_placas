<?php

declare(strict_types=1);

namespace App\Http\Controllers\PriceHub;

use App\PriceHub\PlacasGeradasQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * GET /api/pricehub/placas-geradas?de=Y-m-d&ate=Y-m-d&loja[]=102
 * Contrato em docs/api-pricehub-placas-geradas.md.
 */
final class PlacasGeradas
{
    /** Período máximo por consulta: um dia de virada (01/01) já passa de milhares de requisições */
    public const MAX_DIAS = 7;

    public function __invoke(Request $request, PlacasGeradasQuery $query): JsonResponse
    {
        $dados = $request->validate([
            'de' => ['required', 'date_format:Y-m-d'],
            'ate' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:de'],
            'loja' => ['nullable', 'array', 'max:500'],
            'loja.*' => ['integer', 'min:1'],
        ]);

        $de = Carbon::createFromFormat('Y-m-d', $dados['de'])->startOfDay();
        $ate = Carbon::createFromFormat('Y-m-d', $dados['ate'] ?? $dados['de'])->startOfDay();

        if ($de->diffInDays($ate) >= self::MAX_DIAS) {
            return response()->json([
                'message' => 'Período máximo de '.self::MAX_DIAS.' dias.',
                'errors' => ['ate' => ['Período máximo de '.self::MAX_DIAS.' dias.']],
            ], 422);
        }

        $lojas = array_values(array_unique(array_map('intval', $dados['loja'] ?? [])));

        return response()->json([
            'periodo' => ['de' => $de->toDateString(), 'ate' => $ate->toDateString()],
            'lojas' => $lojas,
            'registros' => $query->buscar($de->toDateString(), $ate->toDateString(), $lojas),
        ]);
    }

    /** GET /api/pricehub/placas-geradas/{requisicao}: o mesmo registro, com os produtos de cada origem */
    public function detalhe(int $requisicao, PlacasGeradasQuery $query): JsonResponse
    {
        $registro = $query->detalhe($requisicao);

        return $registro === null
            ? response()->json(['message' => 'Requisição não encontrada.'], 404)
            : response()->json($registro);
    }
}
