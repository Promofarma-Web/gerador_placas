<?php

namespace App\Models\Gerador;

use Illuminate\Database\Eloquent\Model;

class GeradorCiclo extends Model
{
    protected $connection = 'sqlsrv_secondary';

    protected $table = 'GERADOR_CICLOS';

    protected $primaryKey = 'CICLO_ID';

    public $incrementing = true;

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'INICIO' => 'datetime',
            'FIM' => 'datetime',
        ];
    }
}
