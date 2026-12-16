<?php

namespace App\Models\Gerador;

use Illuminate\Database\Eloquent\Model;
use App\Enums\Gerador\Modo;
use App\Enums\Gerador\NotificacaoStatus;
use App\Enums\Gerador\NotificacaoTipo;

class GeradorNotificacao extends Model
{
    protected $connection = 'sqlsrv_secondary';

    protected $table = 'GERADOR_NOTIFICACOES';

    protected $primaryKey = 'NOTIFICACAO_ID';

    public $incrementing = true;

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'MODO' => Modo::class,
            'TIPO' => NotificacaoTipo::class,
            'STATUS' => NotificacaoStatus::class,
            'CRIADA_EM' => 'datetime',
            'ENVIADA_EM' => 'datetime',
        ];
    }
}
