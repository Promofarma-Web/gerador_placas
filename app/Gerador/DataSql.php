<?php

declare(strict_types=1);

namespace App\Gerador;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Data/hora para comparar com colunas datetime de sqlsrv_secondary.
 * O login do SQL Server está em português e lê 'Y-m-d' como ano-dia-mês: lá vai 'Ymd H:i:s'
 * (formato sem ambiguidade, comparação sargável, sem função na coluna). No SQLite dos testes, 'Y-m-d H:i:s'.
 */
final class DataSql
{
    public static function de(CarbonInterface $data): string
    {
        return DB::connection('sqlsrv_secondary')->getDriverName() === 'sqlsrv'
            ? $data->format('Ymd H:i:s')
            : $data->format('Y-m-d H:i:s');
    }
}
