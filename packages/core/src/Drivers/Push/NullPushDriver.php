<?php

declare(strict_types=1);

namespace Chatom\Drivers\Push;

use Chatom\Contracts\Drivers\PushDriver;
use Chatom\Data\Messages\PushNotificationData;

/**
 * No-op push transport. Drops notifications silently so the domain runs with no
 * FCM/APNs binding — the default in tests and pushless deployments. Push is
 * an optional best-effort channel, so dropping it must never break a flow.
 */
final class NullPushDriver implements PushDriver
{
    public function send(string|int $userId, PushNotificationData $notification): void
    {
        // Intentionally no-op: no push transport configured.
    }

    public function sendBulk(array $userIds, PushNotificationData $notification): void
    {
        // Intentionally no-op: no push transport configured.
    }
}
