<?php

declare(strict_types=1);

namespace App\Services\Notification;

use App\Dto\Notification;
use Illuminate\Support\Facades\Http;

final class NotificationSender
{
    /**
     * Resposta 4xx (recusa definitiva) vira NotificationRejectedException; 5xx vira
     * NotificationServerErrorException (pode ter chegado). As duas são RuntimeException, como antes.
     * Timeout e conexão caída sobem como Illuminate\Http\Client\ConnectionException, sem embrulho:
     * quem chama precisa distinguir "recusada" de "não sei se chegou".
     */
    public function send(Notification $notification): mixed
    {
        $response = Http::baseUrl(config('services.notification.url'))
            ->timeout((int) config('services.notification.timeout', 30))
            ->post('/notifications', $notification->toArray());

        if ($response->clientError()) {
            throw new NotificationRejectedException($response->status(), mb_substr($response->body(), 0, 500));
        }

        if ($response->failed()) {
            throw new NotificationServerErrorException($response->status(), mb_substr($response->body(), 0, 500));
        }

        return $response->json();
    }
}
