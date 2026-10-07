<?php

declare(strict_types=1);

namespace Chatom\Broadcasting\Internal\Drivers;

use Chatom\Realtime\Contracts\BroadcastDriver;
use Illuminate\Support\Facades\Redis;

/**
 * Realtime fan-out by publishing to Redis pub/sub. A WebSocket gateway
 * (laravel-echo-server, soketi, a custom subscriber) listens on these channels
 * and pushes to clients — chatom only publishes, it owns no socket layer.
 *
 * The message format mirrors what Laravel's RedisBroadcaster emits, so an
 * existing Echo + redis subscriber understands chatom events without extra
 * glue: a JSON envelope of { event, data } published to the channel name.
 *
 * Channel naming matches {@see LaravelEchoBroadcastDriver} (`private-`/
 * `presence-` prefixes) so the two broadcast drivers are interchangeable behind
 * the same Echo client.
 */
final readonly class RedisBroadcastDriver implements BroadcastDriver
{
    private const string CHANNEL_PREFIX = 'chatom.channel.';

    private const string USER_PREFIX = 'chatom.user.';

    public function __construct(
        private ?string $connection = null,
    ) {}

    public function toChannel(string $channelId, string $event, array $payload): void
    {
        $this->publish(channel: 'private-'.self::CHANNEL_PREFIX.$channelId, event: $event, payload: $payload);
    }

    public function toUser(string|int $userId, string $event, array $payload): void
    {
        $this->publish(channel: 'private-'.self::USER_PREFIX.$userId, event: $event, payload: $payload);
    }

    public function toPresence(string $channelId, string $event, array $payload): void
    {
        $this->publish(channel: 'presence-'.self::CHANNEL_PREFIX.$channelId, event: $event, payload: $payload);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function publish(string $channel, string $event, array $payload): void
    {
        Redis::connection($this->connection)->command('publish', [
            $channel,
            (string) json_encode(['event' => $event, 'data' => $payload]),
        ]);
    }
}
