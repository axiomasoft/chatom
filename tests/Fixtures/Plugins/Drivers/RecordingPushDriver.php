<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Plugins\Drivers;

use Chatom\Notifications\Contracts\PushDriver;
use Chatom\Notifications\Data\PushNotificationData;

final class RecordingPushDriver implements PushDriver
{
    public function __construct(public readonly string $name) {}

    public function send(string|int $userId, PushNotificationData $notification): void {}

    public function sendBulk(array $userIds, PushNotificationData $notification): void {}
}
