<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Plugins\Drivers;

use Chatom\Actors\Data\ActorRef;
use Chatom\Notifications\Contracts\PushDriver;
use Chatom\Notifications\Data\PushNotificationData;

final class RecordingPushDriver implements PushDriver
{
    public function __construct(public readonly string $name) {}

    public function send(ActorRef $recipient, PushNotificationData $notification): void {}

    public function sendBulk(array $recipients, PushNotificationData $notification): void {}
}
