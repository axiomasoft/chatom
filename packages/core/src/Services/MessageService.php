<?php

declare(strict_types=1);

namespace Chatom\Services;

use Chatom\Contracts\Chatable;
use Chatom\Contracts\MessageRepository;
use Chatom\Data\EditMessageData;
use Chatom\Data\SendMessageData;
use Chatom\Enums\DeleteScope;
use Chatom\Events\MessageDeleted;
use Chatom\Events\MessageEdited;
use Chatom\Events\MessageSending;
use Chatom\Events\MessageSent;
use Chatom\Exceptions\MessageRejectedException;
use Chatom\Models\Channel;
use Chatom\Models\Message;
use Chatom\Pipeline\SendMessagePipeline;
use Chatom\Support\Config;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Pagination\CursorPaginator;

/**
 * The single, thin orchestration point for the message lifecycle. send() is the
 * ONLY way a message enters the system: it fires the cancellable MessageSending,
 * drives the command through the send pipeline (validation -> persist ->
 * side-effects), then fires the MessageSent fact. edit/delete/history orchestrate
 * the repository and events. No business rules live here — those are in the pipes
 * and the channel-type definition.
 */
final readonly class MessageService
{
    public function __construct(
        private SendMessagePipeline $pipeline,
        private MessageRepository $messages,
        private Dispatcher $events,
    ) {}

    /**
     * Send a message. Fires MessageSending first — a listener returning false
     * vetoes the send (MessageRejectedException). On success fires MessageSent
     * with the persisted message.
     *
     * @throws MessageRejectedException
     */
    public function send(SendMessageData $data): Message
    {
        if ($this->vetoed(new MessageSending(data: $data))) {
            throw new MessageRejectedException(reason: 'cancelled');
        }

        $message = $this->pipeline->send($data);

        $this->events->dispatch(new MessageSent(message: $message, data: $data));

        return $message;
    }

    /**
     * Whether a listener vetoed a cancellable event by returning false. until()
     * halts on the first non-null listener response, so a false there cancels
     * the send.
     */
    private function vetoed(object $event): bool
    {
        return $this->events->until($event) === false;
    }

    /**
     * Edit a message body (and optionally its extra data), stamping edited_at,
     * and fire MessageEdited.
     */
    public function edit(Message $message, EditMessageData $data): Message
    {
        $attributes = [
            'body' => $data->body,
            'edited_at' => now(),
        ];

        if ($data->extraData !== null) {
            $attributes['extra_data'] = $data->extraData;
        }

        $message = $this->messages->update(message: $message, attributes: $attributes);

        $this->events->dispatch(new MessageEdited(message: $message));

        return $message;
    }

    /**
     * Soft-delete a message at the given scope (self-only vs everyone) and fire
     * MessageDeleted carrying the actor and scope so listeners fan out correctly.
     */
    public function delete(Message $message, Chatable $actor, DeleteScope $scope): void
    {
        $this->messages->softDelete($message);

        $this->events->dispatch(new MessageDeleted(message: $message, actor: $actor, scope: $scope));
    }

    /**
     * Cursor-paginated channel history, newest first (ADR-003). The limit is
     * clamped to the configured maximum by the repository.
     *
     * @return CursorPaginator<int, Message>
     */
    public function history(Channel $channel, ?string $cursor = null, ?int $limit = null): CursorPaginator
    {
        return $this->messages->getHistory(
            channelId: (string) $channel->getKey(),
            cursor: $cursor,
            limit: $limit ?? Config::paginationDefault(),
            panel: $channel->getAttribute('panel'),
        );
    }
}
