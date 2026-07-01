<?php

declare(strict_types=1);

namespace Chatom\Pipeline\Pipes;

use Chatom\Contracts\Messages\MessagePipe;
use Chatom\Contracts\Messages\MessageRepository;
use Chatom\Data\Messages\SendMessageData;
use Chatom\Enums\Messages\MessageStatus;
use Chatom\Models\Messages\Message;
use Chatom\Pipeline\SendContext;
use Closure;
use Illuminate\Database\QueryException;

/**
 * Pipe 7 — THE BOUNDARY. Persists the message via MessageRepository::create with
 * status = Sent ("accepted by server") and records it on the per-send context.
 * Everything before this pipe is synchronous and may reject the send; everything
 * after is a side-effect on an already-stored message.
 *
 * The pipeline payload stays the SendMessageData command; the persisted Message
 * is published through SendContext so the post-boundary pipes and MessageService
 * can read it without changing the MessagePipe param type.
 *
 * Idempotency (F7), race-safe: a pre-insert SELECT short-circuits the common
 * retry (fast path). Under a real concurrent race two sends can both miss that
 * SELECT and try to insert — the second then trips the unique(channel_id,
 * client_message_id) index. We catch that one violation and re-read the original
 * the winner stored, so a duplicate is never surfaced and the send never 500s.
 */
final readonly class PersistMessage implements MessagePipe
{
    public function __construct(
        private MessageRepository $messages,
        private SendContext $context,
    ) {}

    public function handle(SendMessageData $data, Closure $next): mixed
    {
        $this->context->setMessage($this->persist(data: $data));

        return $next($data);
    }

    private function persist(SendMessageData $data): Message
    {
        $existing = $this->existing(data: $data);

        if ($existing !== null) {
            return $existing;
        }

        try {
            return $this->store(data: $data);
        } catch (QueryException $e) {
            $raced = $this->racedDuplicate(data: $data, exception: $e);

            if ($raced !== null) {
                return $raced;
            }

            throw $e;
        }
    }

    private function store(SendMessageData $data): Message
    {
        return $this->messages->create(
            attributes: [
                'channel_id' => $data->channelId,
                'sender_id' => $data->sender->getChatomId(),
                'type' => $data->type,
                'content' => $data->content?->toArray(),
                'body' => $data->body,
                'status' => MessageStatus::Sent,
                'reply_to_id' => $data->replyToId,
                'parent_id' => $data->parentId,
                'client_message_id' => $data->clientMessageId,
                'silent' => $data->silent,
                'extra_data' => $data->extraData === [] ? null : $data->extraData,
            ],
            panel: $data->panel,
        );
    }

    /**
     * The already-persisted message for this command's client_message_id, or null
     * when this is a first send (or the caller supplied no idempotency key).
     */
    private function existing(SendMessageData $data): ?Message
    {
        if ($data->clientMessageId === null) {
            return null;
        }

        return $this->messages->findByClientMessageId(
            channelId: $data->channelId,
            clientMessageId: $data->clientMessageId,
            panel: $data->panel,
        );
    }

    /**
     * When an insert lost the idempotency race, re-read the winner's row. Returns
     * the original only when the command carried an idempotency key AND the failure
     * was a unique violation that the now-present row explains; otherwise null so
     * the caller rethrows (a genuine DB error must not masquerade as a duplicate).
     */
    private function racedDuplicate(SendMessageData $data, QueryException $exception): ?Message
    {
        if ($data->clientMessageId === null || ! $this->isUniqueViolation($exception)) {
            return null;
        }

        return $this->existing(data: $data);
    }

    /**
     * Whether the QueryException is a unique-constraint violation across drivers:
     * Postgres SQLSTATE 23505, the generic integrity-constraint class 23000
     * (MySQL 1062), or SQLite's "UNIQUE constraint failed" message.
     */
    private function isUniqueViolation(QueryException $exception): bool
    {
        $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());

        if (in_array($sqlState, ['23505', '23000'], strict: true)) {
            return true;
        }

        return str_contains(strtolower($exception->getMessage()), 'unique constraint');
    }
}
