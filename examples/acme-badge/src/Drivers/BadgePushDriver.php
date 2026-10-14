<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Drivers;

use Chatom\Actors\Data\ActorRef;
use Chatom\Notifications\Contracts\PushDriver;
use Chatom\Notifications\Data\PushNotificationData;
use Chatom\Realtime\Contracts\ChannelNamer;
use Illuminate\Contracts\Events\Dispatcher;

/** Push to offline recipients, addressed by the full ActorRef (type and id), delivered as DeliveredFrame events. */
final readonly class BadgePushDriver implements PushDriver
{
    public function __construct(private ChannelNamer $names, private Dispatcher $events) {}

    public function send(ActorRef $to, PushNotificationData $push): void
    {
        $this->events->dispatch(new DeliveredFrame('push', $this->names->user($to), 'push', [
            'title' => $push->title, 'body' => $push->body, 'data' => $push->data,
        ]));
    }

    public function sendBulk(array $to, PushNotificationData $push): void
    {
        foreach ($to as $recipient) {
            $this->send($recipient, $push);
        }
    }
}
