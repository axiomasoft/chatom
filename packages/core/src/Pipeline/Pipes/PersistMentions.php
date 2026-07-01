<?php

declare(strict_types=1);

namespace Chatom\Pipeline\Pipes;

use Chatom\Contracts\Mentions\MentionRepository;
use Chatom\Contracts\Messages\MessagePipe;
use Chatom\Data\Messages\SendMessageData;
use Chatom\Pipeline\SendContext;
use Closure;

/**
 * Pipe 7b — persists the durable mention rows for the just-stored message (F2).
 * Runs AFTER PersistMessage (the boundary) but BEFORE the side-effect pipes, so
 * it executes SYNCHRONOUSLY inside the send transaction: the mention rows commit
 * together with their message, never as a deferred afterCommit side-effect.
 *
 * ParseMentions has already resolved the durable targets into $data->mentions
 * (headless: a token IS the mentioned id, no lookup), so this pipe only writes
 * them. storeForMessage is idempotent on unique(message_id, user_id), so an
 * idempotent resend — where PersistMessage returned the existing message —
 * re-writes the same rows without duplicating them.
 */
final class PersistMentions implements MessagePipe
{
    public function __construct(
        private readonly MentionRepository $mentions,
        private readonly SendContext $context,
    ) {}

    public function handle(SendMessageData $data, Closure $next): mixed
    {
        if ($this->context->hasMessage() && $data->mentions !== []) {
            $this->mentions->storeForMessage(
                messageId: (string) $this->context->message()->getKey(),
                userIds: $data->mentions,
                panel: $data->panel,
            );
        }

        return $next($data);
    }
}
