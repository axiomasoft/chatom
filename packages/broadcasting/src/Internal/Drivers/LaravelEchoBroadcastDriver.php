<?php

declare(strict_types=1);

namespace Chatom\Broadcasting\Internal\Drivers;

use Chatom\Realtime\Contracts\BroadcastDriver;
use Illuminate\Broadcasting\AnonymousEvent;
use Illuminate\Support\Facades\Broadcast;

/**
 * Realtime fan-out over Laravel's broadcasting stack (Echo + Reverb/Pusher/Ably).
 * Each call builds an anonymous {@see AnonymousEvent}
 * via the Broadcast facade, so no per-event classes are needed: the driver just
 * names the channel, the event, and the payload.
 *
 * Channel naming mirrors Laravel's own conventions — the facade prepends
 * `private-`/`presence-`, so we pass the bare logical names:
 *   - toChannel  -> private  `chatom.channel.{channelId}`
 *   - toUser     -> private  `chatom.user.{userId}`
 *   - toPresence -> presence `chatom.channel.{channelId}`
 *
 * Consumers authorize these channels in their own routes/channels.php; chatom
 * never owns the auth callbacks (D-headless). The actual connection (reverb,
 * pusher, redis-via-Echo) is the application's broadcasting config, not ours.
 */
final class LaravelEchoBroadcastDriver implements BroadcastDriver
{
    private const string CHANNEL_PREFIX = 'chatom.channel.';

    private const string USER_PREFIX = 'chatom.user.';

    public function toChannel(string $channelId, string $event, array $payload): void
    {
        Broadcast::private(channel: self::CHANNEL_PREFIX.$channelId)
            ->as($event)
            ->with($payload)
            ->send();
    }

    public function toUser(string|int $userId, string $event, array $payload): void
    {
        Broadcast::private(channel: self::USER_PREFIX.$userId)
            ->as($event)
            ->with($payload)
            ->send();
    }

    public function toPresence(string $channelId, string $event, array $payload): void
    {
        Broadcast::presence(channel: self::CHANNEL_PREFIX.$channelId)
            ->as($event)
            ->with($payload)
            ->send();
    }
}
