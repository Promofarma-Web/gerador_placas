<?php

declare(strict_types=1);

namespace App\Gerador\Envio;

use App\Models\Gerador\GeradorNotificacao;
use App\Services\Notification\NotificationRejectedException;

/**
 * Contrato do envio da notificação a uma loja (implementação: EnvioNotificacaoIntranet).
 * Quem libera ou reenvia depende só disto; a trava dupla (TravaNotificacao), a reivindicação atômica e
 * o ENVIO_INCERTO são garantias da implementação.
 */
interface EnvioNotificacao
{
    /**
     * @param  list<RegistroRequisicao>  $registros  um por requisição (RegistroEnvio na montagem, RegistrosNotificacao::daNotificacao no retry)
     * @param  bool  $comPendentes  true só na liberação MANHA: junta os "pendentes de download" da loja
     *
     * @throws NotificationRejectedException recusa definitiva (4xx): notificação volta para ERRO
     */
    public function enviar(GeradorNotificacao $n, array $registros, bool $comPendentes): void;
}
