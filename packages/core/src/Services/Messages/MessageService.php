<?php

declare(strict_types=1);

namespace Chatom\Services\Messages;

use Chatom\ChatManager;
use Chatom\Content\ChatomDocument;
use Chatom\Content\DocumentValidator;
use Chatom\Content\PlainTextRenderer;
use Chatom\Contracts\Chatable;
use Chatom\Contracts\Messages\MessageRepository;
use Chatom\Data\Messages\EditMessageData;
use Chatom\Data\Messages\SendMessageData;
use Chatom\Enums\Attachments\MediaState;
use Chatom\Enums\Messages\DeleteScope;
use Chatom\Enums\Messages\MessageTransitionCode;
use Chatom\Enums\Operations\ReceiptCode;
use Chatom\Enums\Webhooks\WebhookEvent;
use Chatom\Events\Messages\MessageDeleted;
use Chatom\Events\Messages\MessageEdited;
use Chatom\Events\Messages\MessageSending;
use Chatom\Events\Messages\MessageSent;
use Chatom\Exceptions\ActionNotAllowedException;
use Chatom\Exceptions\Messages\MessageRejectedException;
use Chatom\Exceptions\Messages\MessageTransitionException;
use Chatom\Exceptions\Operations\ReceiptConflictException;
use Chatom\Models\Channels\Channel;
use Chatom\Models\Messages\Message;
use Chatom\Operations\MessageTransitionResult;
use Chatom\Operations\ReceiptRetention;
use Chatom\Panels\Panel;
use Chatom\Panels\PanelRegistry;
use Chatom\Pipeline\SendMessagePipeline;
use Chatom\Policies\Panels\PanelPolicyResolver;
use Chatom\Services\Extensions\ExtensionChildWriter;
use Chatom\Support\Config;
use Chatom\Support\PanelTransaction;
use Chatom\Support\Webhooks\OutboundIntent;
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
        private SendMessagePipeline $pipeline,
        private MessageRepository $messages,
        private Dispatcher $events,
        private DocumentValidator $documentValidator,
        private PlainTextRenderer $plainTextRenderer,
        private ExtensionChildWriter $extensionChildWriter,
        private PanelRegistry $panels,
        private ReceiptRetention $retention,
        private PanelPolicyResolver $policies,
        private Signals $signals,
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
            $this->events->dispatch(new MessageSent(message: $result->message, data: $result->data));
        }

        return $result->message;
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
    public function edit(Message $message, EditMessageData $data, Chatable $actor): Message
    {
        if ($data->expectedRevision === null) {
            throw new MessageTransitionException(
                outcome: MessageTransitionCode::InvalidIntent,
                message: 'Message edit requires expected revision.',
            );
        }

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

        $panel = $this->panels->get($this->panelOf($message));
        $channelId = (string) $message->getAttribute('channel_id');
        $messageId = (string) $message->getKey();

        $result = PanelTransaction::run($panel, function () use (
            $channelId,
            $messageId,
            $attributes,
            $document,
            $data,
            $panel,
            $actor,
        ): MessageTransitionResult {
            $context = $this->messages->lockMessageTransition(
                channelId: $channelId,
                messageId: $messageId,
                panel: $panel->getId(),
            );

            if (! $context->message instanceof Message || ! $this->policies->forMessage($context->message)->update($actor, $context->message)) {
                throw new ActionNotAllowedException("Actor may not edit message [{$messageId}].");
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
                    panel: $panel->getId(),
                );
                OutboundIntent::stage(
                    panel: $panel,
                    event: WebhookEvent::MessageUpdated,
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
            $this->events->dispatch(new MessageEdited(message: $message));
        }

        return $message;
    }

    /**
     * Soft-delete a message at the given scope (self-only vs everyone) and fire
     * MessageDeleted carrying the actor and scope so listeners fan out correctly.
     */
    public function delete(Message $message, Chatable $actor, DeleteScope $scope, int $expectedRevision): void
    {
        // Core does not store a per-viewer hide. Both scopes leave a content-free
        // tombstone and keep the receipt so a retry cannot restore the body.
        $panel = $this->panels->get($this->panelOf($message));

        $messageId = (string) $message->getKey();
        $channelId = (string) $message->getAttribute('channel_id');

        $result = PanelTransaction::run($panel, function () use ($messageId, $channelId, $panel, $actor, $expectedRevision): MessageTransitionResult {
            $context = $this->messages->lockMessageTransition(
                channelId: $channelId,
                messageId: $messageId,
                panel: $panel->getId(),
            );

            if (! $context->message instanceof Message || ! $this->policies->forMessage($context->message)->delete($actor, $context->message)) {
                throw new ActionNotAllowedException("Actor may not delete message [{$messageId}].");
            }

            $result = $this->messages->transitionMessageDelete($context, $expectedRevision);

            if ($result->code === MessageTransitionCode::Created) {
                $this->retention->mark(
                    panel: $panel,
                    resourceType: 'message',
                    resourceId: $messageId,
                    retention: 'resource_deleted',
                );
                OutboundIntent::stage(
                    panel: $panel,
                    event: WebhookEvent::MessageDeleted,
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
            $this->events->dispatch(new MessageDeleted(message: $deleted, actor: $actor, scope: $scope));
        }
    }

    /**
     * Remove the message row. The receipt stays so the same key cannot create
     * another message. Replay is not_found (D09); the body is not returned.
     */
    public function purge(Message $message): void
    {
        $panel = $this->panels->get($this->panelOf($message));

        $messageId = (string) $message->getKey();

        if ($this->deliveryBlocksPurge(panel: $panel, messageId: $messageId)) {
            throw new MessageRejectedException(reason: 'attachment_purge_blocked');
        }

        PanelTransaction::run($panel, function () use ($message, $panel, $messageId): void {
            $this->deleteAttachmentBlobs(message: $message, panel: $panel);
            $this->retention->mark(
                panel: $panel,
                resourceType: 'message',
                resourceId: $messageId,
                retention: 'resource_purged',
            );
            $message->forceDelete();
        });
    }

    private function deliveryBlocksPurge(Panel $panel, string $messageId): bool
    {
        $table = $panel->table('webhook_deliveries');
        $connection = PanelTransaction::connection($panel);

        if (! $connection->getSchemaBuilder()->hasTable($table)) {
            return false;
        }

        $payloads = $connection->table($table)
            ->whereIn('status', ['pending', 'leased'])
            ->pluck('payload');

        foreach ($payloads as $payload) {
            $decoded = is_string($payload) ? json_decode($payload, true) : $payload;

            if (! is_array($decoded)) {
                continue;
            }

            if (($decoded['message_id'] ?? null) === $messageId) {
                return true;
            }
        }

        return false;
    }

    private function deleteAttachmentBlobs(Message $message, Panel $panel): void
    {
        $connection = PanelTransaction::connection($panel);
        $table = $panel->table('attachments');

        if (! $connection->getSchemaBuilder()->hasTable($table)) {
            return;
        }

        $attachmentModel = $panel->model('attachment');

        if (! class_exists($attachmentModel)) {
            // A core-only install has no attachment model or storage driver. A
            // leftover attachment table from an earlier install must retain its
            // rows and bytes until the owning package is available to purge them.
            if ($connection->table($table)->where('message_id', (string) $message->getKey())->exists()) {
                throw new MessageRejectedException(reason: 'attachment_purge_blocked');
            }

            return;
        }

        $message->loadMissing('attachments');

        foreach ($message->attachments as $attachment) {
            if ($attachment->state !== MediaState::Deleted) {
                $locator = $attachment->storage_key ?: $attachment->url;

                if ($locator !== '') {
                    $name = $attachment->storage_driver ?: $panel->driverOverride('storage');
                    $driver = app(ChatManager::class)->storageDriver($name);

                    if (! $driver->delete($locator)) {
                        throw new MessageRejectedException(reason: 'attachment_delete_failed');
                    }
                }
            }

            $attachment->delete();
        }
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

    private function finishMessageMutation(Message $message, MessageTransitionResult $result): Message
    {
        if ($result->code === MessageTransitionCode::StaleRevision
            || $result->code === MessageTransitionCode::InvalidIntent) {
            throw new MessageTransitionException(
                outcome: $result->code,
                message: "Message [{$message->getKey()}] transition was rejected [{$result->code->value}].",
            );
        }

        if (! $result->message instanceof Message) {
            throw new MessageTransitionException(
                outcome: MessageTransitionCode::InvalidIntent,
                message: "Message [{$message->getKey()}] transition finished without a row.",
            );
        }

        return $result->message;
    }
}
