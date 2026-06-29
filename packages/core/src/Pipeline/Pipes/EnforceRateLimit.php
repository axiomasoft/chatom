<?php

declare(strict_types=1);

namespace Chatom\Pipeline\Pipes;

use Chatom\Contracts\ChannelRepository;
use Chatom\Contracts\MessagePipe;
use Chatom\Data\SendMessageData;
use Chatom\Exceptions\RateLimitExceededException;
use Chatom\Support\ChannelTypeDefinition;
use Chatom\Support\ChannelTypeRegistry;
use Chatom\Support\Config;
use Closure;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Pipe 6 — enforce per-sender, per-channel slow mode. Runs BEFORE PersistMessage
 * and may reject with RateLimitExceededException carrying the cooldown. The
 * window comes from the channel type's slowModeSeconds; a zero floor is a no-op.
 * Uses Laravel's RateLimiter so the cooldown survives across requests/workers.
 */
final class EnforceRateLimit implements MessagePipe
{
    public function __construct(
        private readonly ChannelRepository $channels,
        private readonly ChannelTypeRegistry $types,
    ) {}

    public function handle(SendMessageData $data, Closure $next): mixed
    {
        $channel = $this->channels->find(id: $data->channelId, panel: $data->panel);
        $channelType = $channel === null ? 'messaging' : $channel->type;
        $slowMode = $this->definition($channelType)->slowModeSeconds;

        if ($slowMode <= 0) {
            return $next($data);
        }

        $key = $this->key(data: $data);

        if (RateLimiter::tooManyAttempts(key: $key, maxAttempts: 1)) {
            throw new RateLimitExceededException(retryAfter: RateLimiter::availableIn(key: $key));
        }

        RateLimiter::hit(key: $key, decaySeconds: $slowMode);

        return $next($data);
    }

    private function key(SendMessageData $data): string
    {
        $panel = $data->panel ?? 'default';

        return "chatom:slowmode:{$panel}:{$data->channelId}:{$data->sender->getChatomId()}";
    }

    private function definition(string $channelType): ChannelTypeDefinition
    {
        if ($this->types->has($channelType)) {
            return $this->types->get($channelType);
        }

        return ChannelTypeDefinition::fromArray(Config::channelTypes()[$channelType] ?? []);
    }
}
