<?php

namespace App\Models\Gerador;

use Illuminate\Database\Eloquent\Model;

class GeradorLoja extends Model
{
    protected $connection = 'sqlsrv_secondary';

    protected $table = 'GERADOR_LOJAS';

    protected $primaryKey = 'LOJA';

    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'ATUALIZADO_EM' => 'datetime',
        ];
    }
}
