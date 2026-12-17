<?php

declare(strict_types=1);

namespace App\Services\Notification;

use RuntimeException;

/** O serviço de notificação recusou o envio com 4xx: o aviso não foi aceito e pode ser reenviado */
final class NotificationRejectedException extends RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $body = '')
    {
        parent::__construct("Serviço de notificação recusou o envio (HTTP {$status})");
    }
}
