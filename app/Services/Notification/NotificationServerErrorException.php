<?php

declare(strict_types=1);

namespace App\Services\Notification;

use RuntimeException;

/**
 * O serviço de notificação respondeu 5xx. Não é recusa definitiva: o serviço (ou o proxy à frente dele,
 * no caso de 502/504) pode ter gravado o aviso antes de falhar. Quem chama trata como "não sei se chegou".
 */
final class NotificationServerErrorException extends RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $body = '')
    {
        parent::__construct("Serviço de notificação falhou (HTTP {$status}); o aviso pode ter chegado");
    }
}
