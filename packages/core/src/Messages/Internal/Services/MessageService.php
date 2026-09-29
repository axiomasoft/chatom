<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Services;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Authorization\Internal\Policies\SpacePolicyResolver;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Data\PaginationLimits;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Internal\Services\DocumentValidator;
use Chatom\Documents\Internal\Services\ExtensionChildWriter;
use Chatom\Documents\Internal\Services\PlainTextRenderer;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\SendMessage;
use Chatom\Messages\Enums\DeleteScope;
use Chatom\Messages\Events\MessageDeleted;
use Chatom\Messages\Events\MessageEdited;
use Chatom\Messages\Events\MessageSending;
use Chatom\Messages\Events\MessageSent;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Exceptions\MessageTransitionException;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Internal\Data\EditMessageInput;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Enums\MessageTransitionCode;
use Chatom\Messages\Internal\Pipeline\SendMessagePipeline;
use Chatom\Messages\Internal\Views\MessageViewMapper;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Enums\ReceiptCode;
use Chatom\Operations\Exceptions\ReceiptConflictException;
use Chatom\Operations\Internal\Data\MessageSendResult;
use Chatom\Operations\Internal\Data\MessageTransitionResult;
use Chatom\Operations\Internal\Services\ReceiptRetention;
use Chatom\Outbox\Enums\OutboxEvent;
use Chatom\Outbox\Internal\Data\OutboundIntent;
use Chatom\Plugins\LegacyRegistration;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Telemetry\Signals;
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
        private SpaceTransactions $transactions,
        private PaginationLimits $pagination,
        private SendMessagePipeline $pipeline,
        private MessageRepository $messages,
        private Dispatcher $events,
        private DocumentValidator $documentValidator,
        private PlainTextRenderer $plainTextRenderer,
        private ExtensionChildWriter $extensionChildWriter,
        private SpaceRegistry $spaces,
        private ReceiptRetention $retention,
        private SpacePolicyResolver $policies,
        private Signals $signals,
        private ActorDirectory $actors,
        private MessageViewMapper $views,
    ) {}

    /**
     * Send a message. Fires MessageSending first — a listener returning false
     * vetoes the send (MessageRejectedException). On success fires MessageSent
     * with the persisted message.
     *
     * @throws MessageRejectedException
     */
    public function send(SendMessageInput $data): Message
    {
        return $this->sendWithReceipt($data)->message;
    }

    public function sendWithReceipt(SendMessageInput $data): MessageSendResult
    {
        if ($this->vetoed(new MessageSending(command: new SendMessage(
            channel: ChannelId::from($data->channelId),
            sender: $this->actors->refOf($data->sender),
            content: $data->content ?? MessageDocument::fromPlainText($data->body),
            space: SpaceId::from($data->space ?? 'default'),
            clientMessageId: $data->clientMessageId,
            silent: $data->silent,
            replyTo: $data->replyToId === null ? null : MessageId::from($data->replyToId),
            parent: $data->parentId === null ? null : MessageId::from($data->parentId),
            type: $data->type,
            extraData: $data->extraData,
            contributions: $data->contributions,
        )))) {
            $this->signals->sendOutcome(operation: 'message.send', outcome: 'rejected');

            throw new MessageRejectedException(reason: 'cancelled');
        }

        try {
            $result = $this->pipeline->send($data);
        } catch (ReceiptConflictException $exception) {
            $this->signals->sendOutcome(operation: 'message.send', outcome: 'conflict');

            throw $exception;
        }

        $this->signals->sendOutcome(operation: 'message.send', outcome: $result->code->value);

        if ($result->code === ReceiptCode::Created) {
            $this->events->dispatch(new MessageSent(space: SpaceId::from($result->data->space ?? 'default'), message: $this->views->map($result->message, $this->spaces->get($result->data->space ?? 'default')), clientMessageId: $result->data->clientMessageId));
        }

        return $result;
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
     * (PersistExtensionNodeState) drives, never a duplicate.
     *
     * TODO(realtime-slice): the message.updated broadcast still carries only the
     * derived `body`; add the `content` document to the payload there (DEFER #4 —
     * belongs to the realtime/render slice, not this content boundary).
     *
     * @throws MessageRejectedException
     */
    public function edit(Message $message, EditMessageInput $data, Actor $actor): Message
    {
        if ($data->expectedRevision === null) {
            throw MessageTransitionException::fromOutcome(
                outcome: MessageTransitionCode::InvalidIntent->value,
                message: 'Message edit requires expected revision.',
            );
        }

        $document = $data->content ?? MessageDocument::fromPlainText($data->body);

        $this->documentValidator->validate(document: $document);

        $attributes = [
            'content' => $document->toArray(),
            'body' => $this->plainTextRenderer->render(document: $document),
            'edited_at' => now(),
        ];

        if ($data->extraData !== null) {
            $attributes['extra_data'] = $data->extraData;
        }

        $space = $this->spaces->get($this->spaceOf($message));
        $channelId = (string) $message->getAttribute('channel_id');
        $messageId = (string) $message->getKey();

        $result = $this->transactions->run($space->spaceId(), function () use (
            $channelId,
            $messageId,
            $attributes,
            $document,
            $data,
            $space,
            $actor,
        ): MessageTransitionResult {
            $context = $this->messages->lockMessageTransition(
                channelId: $channelId,
                messageId: $messageId,
                space: $space->getId(),
            );

            if (! $context->message instanceof Message || ! $this->policies->forMessage($context->message)->update($actor, $context->message)) {
                throw ActionNotAllowedException::forMessage("Actor may not edit message [{$messageId}].");
            }
            $outcome = $this->messages->transitionMessageUpdate(
                context: $context,
                attributes: $attributes,
                expectedRevision: $data->expectedRevision,
            );

            if ($outcome->code === MessageTransitionCode::Created && $outcome->message instanceof Message) {
                $this->extensionChildWriter->reconcile(
                    document: $document,
                    messageId: $messageId,
                    space: $space->getId(),
                );
                OutboundIntent::stage(
                    space: $space,
                    event: OutboxEvent::MessageUpdated,
                    eventId: 'message.updated:'.$messageId.':'.$outcome->message->revision,
                    payload: [
                        'message_id' => $messageId,
                        'channel_id' => $channelId,
                    ],
                    topic: $channelId,
                    resourceRevision: (int) $outcome->message->revision,
                    channelPosition: (int) $outcome->message->position,
                );
            }

            return $outcome;
        });

        $message = $this->finishMessageMutation(
            message: $message,
            result: $result,
        );

        if ($result->code === MessageTransitionCode::Created) {
            $this->events->dispatch(new MessageEdited(space: SpaceId::from($space->getId()), message: $this->views->map($message, $space)));
        }

        return $message;
    }

    /**
     * Soft-delete a message at the given scope (self-only vs everyone) and fire
     * MessageDeleted carrying the actor and scope so listeners fan out correctly.
     */
    public function delete(Message $message, Actor $actor, DeleteScope $scope, int $expectedRevision): void
    {
        // Core does not store a per-viewer hide. Both scopes leave a content-free
        // tombstone and keep the receipt so a retry cannot restore the body.
        $space = $this->spaces->get($this->spaceOf($message));

        $messageId = (string) $message->getKey();
        $channelId = (string) $message->getAttribute('channel_id');

        $result = $this->transactions->run($space->spaceId(), function () use ($messageId, $channelId, $space, $actor, $expectedRevision): MessageTransitionResult {
            $context = $this->messages->lockMessageTransition(
                channelId: $channelId,
                messageId: $messageId,
                space: $space->getId(),
            );

            if (! $context->message instanceof Message || ! $this->policies->forMessage($context->message)->delete($actor, $context->message)) {
                throw ActionNotAllowedException::forMessage("Actor may not delete message [{$messageId}].");
            }

            $result = $this->messages->transitionMessageDelete($context, $expectedRevision);

            if ($result->code === MessageTransitionCode::Created) {
                $this->retention->mark(
                    space: $space,
                    resourceType: 'message',
                    resourceId: $messageId,
                    retention: 'resource_deleted',
                );
                OutboundIntent::stage(
                    space: $space,
                    event: OutboxEvent::MessageDeleted,
                    eventId: 'message.deleted:'.$messageId.':'.$expectedRevision,
                    payload: [
                        'message_id' => $messageId,
                        'channel_id' => $channelId,
                    ],
                    topic: $channelId,
                    resourceRevision: $expectedRevision + 1,
                    channelPosition: (int) $context->message->position,
                );
            }

            return $result;
        });

        $deleted = $this->finishMessageMutation($message, $result);
        $message->setRawAttributes($deleted->getAttributes(), true);

        if ($result->code === MessageTransitionCode::Created) {
            $this->events->dispatch(new MessageDeleted(space: SpaceId::from($space->getId()), message: $this->views->map($deleted, $space), actor: $this->actors->refOf($actor), scope: $scope));
        }
    }

    /**
     * Remove the message row. The receipt stays so the same key cannot create
     * another message. Replay is not_found (D09); the body is not returned.
     */
    public function purge(Message $message): void
    {
        $space = $this->spaces->get($this->spaceOf($message));

        $messageId = (string) $message->getKey();

        $this->transactions->run($space->spaceId(), function () use ($message, $space, $messageId): void {
            foreach (LegacyRegistration::purgeMembers(app()) as $member) {
                $member->purge($space, $message);
            }
            $this->retention->mark(
                space: $space,
                resourceType: 'message',
                resourceId: $messageId,
                retention: 'resource_purged',
            );
            $message->forceDelete();
        });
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
            limit: $limit ?? $this->pagination->defaultLimit,
            space: $channel->getAttribute('space'),
        );
    }

    /**
     * The space a message lives on, read from its discriminator column — the
     * 'default' space name when the column is null (the child-row write keys on the
     * concrete space name, mirroring PersistExtensionNodeState).
     */
    private function spaceOf(Message $message): string
    {
        $space = $message->getAttribute('space');

        return is_string($space) && $space !== '' ? $space : 'default';
    }

    private function finishMessageMutation(Message $message, MessageTransitionResult $result): Message
    {
        if ($result->code === MessageTransitionCode::StaleRevision
            || $result->code === MessageTransitionCode::InvalidIntent) {
            throw MessageTransitionException::fromOutcome(
                outcome: $result->code->value,
                message: "Message [{$message->getKey()}] transition was rejected [{$result->code->value}].",
            );
        }

        if (! $result->message instanceof Message) {
            throw MessageTransitionException::fromOutcome(
                outcome: MessageTransitionCode::InvalidIntent->value,
                message: "Message [{$message->getKey()}] transition finished without a row.",
            );
        }

        return $result->message;
    }
}
