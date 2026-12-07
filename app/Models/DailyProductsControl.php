<?php

namespace App\Models;

use App\Query\DailyProductsQuery;
use Illuminate\Database\Eloquent\Model;

/** Fila de produtos do products:recover; as demais rotinas de reimpressão continuam na ETIQUETA_PLACAS_RESULTADO (DailyProducts) */
class DailyProductsControl extends Model
{
    protected $connection = 'sqlsrv';

    protected $table = 'ETIQUETA_PLACAS_RESULTADO_CONTROLE';

    protected $primaryKey = 'ID_CONTROLE';

    public $timestamps = false;

    public static function getDailyProducts(array $lojas, bool $todos = false)
    {
        return DailyProductsQuery::getDailyProducts($lojas, $todos);
    }

    public static function getStores(): array
    {
        return DailyProductsQuery::getStores();
    }
}
