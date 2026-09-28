<?php

declare(strict_types=1);

namespace Chatom\Notifications\Internal\Drivers;

use Chatom\Notifications\Contracts\PushDriver;
use Chatom\Notifications\Data\PushNotificationData;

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
