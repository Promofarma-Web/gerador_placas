<?php

declare(strict_types=1);

namespace App\Query;

use App\Models\DailyProducts;

class ClubProductsQuery
{
    /** IDs de ETIQUETA_PLACAS_RESULTADO (nameplate_label_printing) que são produtos do clube */
    public static function clubIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        /** SQL Server aceita no máximo 2100 parâmetros por consulta */
        return collect(array_chunk(array_values(array_unique($ids)), 2000))
            ->flatMap(fn (array $chunk) => DailyProducts::query()
                ->whereIn('ID', $chunk)
                ->where('PROCFIT_TIPO', 'PROMOCLUBE')
                ->pluck('ID'))
            ->map(fn ($id): int => (int) $id)
            ->all();
    }
}
