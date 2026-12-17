<?php

declare(strict_types=1);

namespace App\Gerador\Envio;

use App\Models\Gerador\GeradorNotificacao;
use App\Services\Notification\NotificationRejectedException;

/**
 * Contrato do envio da notificação da intranet a uma loja (implementação: App\Gerador\EnvioNotificacao).
 * Quem libera ou reenvia depende só disto; a trava dupla, a reivindicação atômica e o ENVIO_INCERTO
 * são garantias da implementação.
 */
interface EnviaNotificacao
{
    /**
     * @param  array  $registros  um item por requisição, no formato de RegistrosNotificacao::daNotificacao
     *                            (['requisicao' => int, 'paths' => list<string>, 'folhas' => Collection|array, 'gondola' => list<array>])
     * @param  bool  $comPendentes  true só na liberação MANHA: junta os "pendentes de download" da loja
     *
     * @throws NotificationRejectedException recusa definitiva (4xx): notificação volta para ERRO
     */
    public function enviar(GeradorNotificacao $n, array $registros, bool $comPendentes): void;

    /** Trava dupla: modo produção e gerador.notificar_lojas estritamente true */
    public static function podeNotificarLojas(): bool;
}
