<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Dto\Notification;
use App\Events\PaperGenerated;
use App\Query\NotificationPaperQuery;
use App\Query\PendingDownloadQuery;
use App\Services\Notification\NotificationSender;

final class NotifyStore
{
    public function __construct(
        public readonly NotificationSender $sender,
        private readonly PendingDownloadQuery $pendentes,
    ) {}

    public function handle(PaperGenerated $event): void
    {
        if (! $event->notify) {
            return;
        }

        $payload = Notification::fromLogger(
            logger: $event->logger,
            content: view('notification-content', [
                'registros' => [[
                    'paths' => $event->paths,
                    'folhas' => NotificationPaperQuery::getPapersByRequest($event->logger),
                ]],
                'pendentes' => $this->pendentes->getByStore((int) $event->logger->LOJA),
            ]),
        );

        $this->sender->send($payload);
    }
}
