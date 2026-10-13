<?php

declare(strict_types=1);

namespace Chatom\Notifications\Contracts;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Notifications\Data\PushNotificationData;

/**
 * Delivers push notifications to offline recipients. Null by default; FCM/APNs
 * implementations are add-ons.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface PushDriver
{
    public function send(string|int $userId, PushNotificationData $notification): void;

    /**
     * @param  array<int, string|int>  $userIds
     */
    public function sendBulk(array $userIds, PushNotificationData $notification): void;
}
