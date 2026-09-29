<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Mentions\Internal\Contracts\MentionRepository;
use Chatom\Messages\Contracts\MessagePipe;
use Chatom\Messages\Contracts\MessagePipeData;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Pipeline\SendContext;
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
final readonly class PersistMentions implements MessagePipe
{
    public function __construct(
        private MentionRepository $mentions,
        private SendContext $context,
    ) {}

    public function handle(MessagePipeData $data, Closure $next): mixed
    {
        $data = SendMessageInput::fromPipe($data);

        if ($this->context->hasMessage() && $data->mentions !== []) {
            $this->mentions->storeForMessage(
                messageId: (string) $this->context->message()->getKey(),
                userIds: $data->mentions,
                space: $data->space,
            );
        }

        return $next($data);
    }
}
