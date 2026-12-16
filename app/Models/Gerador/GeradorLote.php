<?php

namespace App\Models\Gerador;

use Illuminate\Database\Eloquent\Model;
use App\Enums\Gerador\LoteOrigem;
use App\Enums\Gerador\LoteStatus;
use App\Enums\Gerador\Modo;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GeradorLote extends Model
{
    protected $connection = 'sqlsrv_secondary';

    protected $table = 'GERADOR_LOTES';

    protected $primaryKey = 'LOTE_ID';

    public $incrementing = true;

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'ORIGEM' => LoteOrigem::class,
            'MODO' => Modo::class,
            'STATUS' => LoteStatus::class,
            'LIBERAR_A_PARTIR' => 'date',
            'PUBLICADO_EM' => 'datetime',
            'PREPARADO_EM' => 'datetime',
            'LIBERADO_EM' => 'datetime',
        ];
    }

    public function notificacao(): BelongsTo
    {
        return $this->belongsTo(GeradorNotificacao::class, 'NOTIFICACAO_ID', 'NOTIFICACAO_ID');
    }

    public function ciclo(): BelongsTo
    {
        return $this->belongsTo(GeradorCiclo::class, 'CICLO_ID', 'CICLO_ID');
    }
}
