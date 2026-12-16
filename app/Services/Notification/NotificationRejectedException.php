<?php

declare(strict_types=1);

namespace App\Services\Notification;

use RuntimeException;

/** O serviço de notificação respondeu com erro (4xx/5xx): a notificação não foi aceita e pode ser reenviada */
final class NotificationRejectedException extends RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $body = '')
    {
        parent::__construct("Serviço de notificação recusou o envio (HTTP {$status})");
    }
}
