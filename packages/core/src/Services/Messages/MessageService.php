<?php

declare(strict_types=1);

namespace Chatom\Services\Messages;

use Chatom\Content\ChatomDocument;
use Chatom\Content\DocumentValidator;
use Chatom\Content\PlainTextRenderer;
use Chatom\Contracts\Chatable;
use Chatom\Contracts\Messages\MessageRepository;
use Chatom\Data\Messages\EditMessageData;
use Chatom\Data\Messages\SendMessageData;
use Chatom\Enums\Messages\DeleteScope;
use Chatom\Events\Messages\MessageDeleted;
use Chatom\Events\Messages\MessageEdited;
use Chatom\Events\Messages\MessageSending;
use Chatom\Events\Messages\MessageSent;
use Chatom\Exceptions\Messages\MessageRejectedException;
use Chatom\Models\Channels\Channel;
use Chatom\Models\Messages\Message;
use Chatom\Pipeline\SendMessagePipeline;
use Chatom\Services\Extensions\ExtensionChildWriter;
use Chatom\Support\Config;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Support\Facades\DB;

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
        private DocumentValidator $documentValidator,
        private PlainTextRenderer $plainTextRenderer,
        private ExtensionChildWriter $extensionChildWriter,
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
     * Edit a message: re-validate the canonical `content` document and re-derive
     * the plaintext `body` through the SAME DocumentValidator + PlainTextRenderer
     * the send path uses, then update BOTH `content` and `body` (and optionally
     * extra data) atomically — so the canonical doc never desyncs from the derived
     * plaintext that search/notifications read. A plain-string edit is wrapped into
     * a single-paragraph document by EditMessageRequest (back-compat). Stamps
     * edited_at and fires MessageEdited.
     *
     * The same size/node bounds the send path applies (FIX 2) hold here, because
     * the reused DocumentValidator enforces them inside validate().
     *
     * Extension child rows are RECONCILED to the edited document inside the same
     * transaction (review finding #3): new stateful instanceIds get a child row,
     * existing ones are refreshed, and a row whose instanceId no longer appears in
     * the document is DELETED — so an edit that removes an extension cleans up its
     * row. The per-node write reuses the SAME ExtensionChildWriter the send pipe
     * (AttachExtensions) drives, never a duplicate.
     *
     * TODO(realtime-slice): the message.updated broadcast still carries only the
     * derived `body`; add the `content` document to the payload there (DEFER #4 —
     * belongs to the realtime/render slice, not this content boundary).
     *
     * @throws MessageRejectedException
     */
    public function edit(Message $message, EditMessageData $data): Message
    {
        $document = $data->content ?? ChatomDocument::fromPlainText($data->body);

        $this->documentValidator->validate(document: $document);

        $attributes = [
            'content' => $document->toArray(),
            'body' => $this->plainTextRenderer->render(document: $document),
            'edited_at' => now(),
        ];

        if ($data->extraData !== null) {
            $attributes['extra_data'] = $data->extraData;
        }

        $message = DB::transaction(function () use ($message, $attributes, $document): Message {
            $message = $this->messages->update(message: $message, attributes: $attributes);

            $this->extensionChildWriter->reconcile(
                document: $document,
                messageId: (string) $message->getKey(),
                panel: $this->panelOf($message),
            );

            return $message;
        });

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

    /**
     * The panel a message lives on, read from its discriminator column — the
     * 'default' panel name when the column is null (the child-row write keys on the
     * concrete panel name, mirroring AttachExtensions).
     */
    private function panelOf(Message $message): string
    {
        $panel = $message->getAttribute('panel');

        return is_string($panel) && $panel !== '' ? $panel : 'default';
    }
}
