<?php

namespace App\Models\Gerador;

use Illuminate\Database\Eloquent\Model;

class GeradorGondolaVigente extends Model
{
    protected $connection = 'sqlsrv_secondary';

    protected $table = 'GERADOR_GONDOLA_VIGENTE';

    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'LIBERADO_EM' => 'datetime',
        ];
    }
}
