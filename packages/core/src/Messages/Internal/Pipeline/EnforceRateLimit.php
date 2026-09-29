<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Channels\ChannelTypeRegistry;
use Chatom\Channels\Data\ChannelTypeDefinition;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Config;
use Chatom\Messages\Contracts\MessagePipe;
use Chatom\Messages\Contracts\MessagePipeData;
use Chatom\Messages\Exceptions\RateLimitExceededException;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Internal\ScopeResolver;
use Chatom\Spaces\Space;
use Closure;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Pipe 6 — enforce per-sender, per-channel slow mode. Runs BEFORE PersistMessage
 * and may reject with RateLimitExceededException carrying the cooldown. The
 * window comes from the channel type's slowModeSeconds; a zero floor is a no-op.
 * Uses Laravel's RateLimiter so the cooldown survives across requests/workers.
 *
 * Idempotency precedence (F7): a legitimate retry of an already-persisted
 * client_message_id is NOT a new attempt, so it must pass through without
 * tripping slow mode (PersistMessage then short-circuits to the original row).
 */
final readonly class EnforceRateLimit implements MessagePipe
{
    public function __construct(
        private ChannelRepository $channels,
        private ChannelTypeRegistry $types,
        private MessageRepository $messages,
        private ScopeResolver $scopes,
    ) {}

    public function handle(MessagePipeData $data, Closure $next): mixed
    {
        $data = SendMessageInput::fromPipe($data);

        if ($this->isIdempotentRetry(data: $data)) {
            return $next($data);
        }

        $channel = $this->channels->find(id: $data->channelId, space: $data->space);
        $channelType = $channel instanceof Channel ? $channel->type : 'messaging';
        $space = $this->scopes->space($data->space);
        $slowMode = (int) ($space->settingValue('slow_mode') ?? $this->definition($channelType)->slowModeSeconds);

        if ($slowMode <= 0) {
            return $next($data);
        }

        $key = $this->key(data: $data, space: $space);

        if (RateLimiter::tooManyAttempts(key: $key, maxAttempts: 1)) {
            throw new RateLimitExceededException(retryAfter: RateLimiter::availableIn(key: $key));
        }

        RateLimiter::hit(key: $key, decaySeconds: $slowMode);

        return $next($data);
    }

    /**
     * Whether this command re-sends an already-persisted client_message_id. Such a
     * retry is idempotent (PersistMessage returns the original), so charging slow
     * mode against it would wrongly reject a safe retry.
     */
    private function isIdempotentRetry(SendMessageInput $data): bool
    {
        if ($data->clientMessageId === null) {
            return false;
        }

        return $this->messages->findByClientMessageId(
            channelId: $data->channelId,
            clientMessageId: $data->clientMessageId,
            space: $data->space,
            senderId: $data->sender->getChatomId(),
        ) instanceof Message;
    }

    private function key(SendMessageInput $data, Space $space): string
    {
        return $this->scopes->cacheKey(
            'slowmode',
            $space->getId(),
            $data->channelId,
            (string) $data->sender->getChatomId(),
        );
    }

    private function definition(string $channelType): ChannelTypeDefinition
    {
        if ($this->types->has($channelType)) {
            return $this->types->get($channelType);
        }

        return ChannelTypeDefinition::fromArray(Config::channelTypes()[$channelType] ?? []);
    }
}
