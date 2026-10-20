<?php

declare(strict_types=1);

namespace Chatom\Forum\Moderation\Internal\Pipeline;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Audit\Enums\AuditAction;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Errors\Enums\ErrorCode;
use Chatom\Forum\Internal\Pipeline\Facts\ForumAuditEntry;
use Chatom\Forum\Internal\Pipeline\Facts\ModeratedPost;
use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Forum\Moderation\Internal\Data\RestorePostCommand;
use Chatom\Forum\Moderation\Internal\Models\ForumModerationAction;
use Chatom\Forum\Moderation\Internal\Persistence\ForumModerationReadRepository;
use Chatom\Forum\Moderation\Internal\Persistence\ForumModerationStoreRepository;
use Chatom\Forum\Moderation\Internal\Services\ForumModerationAuthorization;
use Chatom\Forum\Ranking\Internal\Services\RecomputeTopicScoresService;
use Chatom\Forum\Topics\Internal\Persistence\ForumTopicReadRepository;
use Chatom\Messages\Contracts\MessageTransitions;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Exceptions\MessageTransitionException;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Outbox\Contracts\OutboundEventSink;
use Chatom\Outbox\Enums\OutboxEvent;
use Illuminate\Validation\ValidationException;

/**
 * forum.restore-post / Persist: reverts a hidden forum post to the status it held before the hide (read from the
 * hide's audit row), in the operation's one transaction, and records a restore audit row. Restoring a post that is
 * not hidden is a 422. The grant is re-checked on the locked row, like the hide.
 */
final readonly class PersistRestorePost implements Stage
{
    public function __construct(
        private MessageTransitions $messages,
        private ForumModerationStoreRepository $audit,
        private ForumModerationReadRepository $auditReads,
        private ForumModerationAuthorization $authorization,
        private ActorDirectory $actors,
        private RecomputeTopicScoresService $scores,
        private ForumTopicReadRepository $topics,
        private OutboundEventSink $events,
    ) {}

    public function handle(OperationContext $context): void
    {
        $command = $context->command();
        assert($command instanceof RestorePostCommand);

        $messageId = StoredValue::string($command->message->getKey());
        $channelId = StoredValue::string($command->message->getAttribute('channel_id'));
        $actorId = $this->actors->refOf($command->actor);

        $locked = $this->messages->lock(
            channelId: $channelId,
            messageId: $messageId,
            space: $context->space()->value,
        );

        if (! $locked->message instanceof Message) {
            throw MessageTransitionException::fromOutcome(
                outcome: ErrorCode::InvalidIntent->value,
                message: "Restore for message [{$messageId}] has no live target.",
            );
        }

        if (! $this->authorization->canModerate(channel: $locked->channel, actor: $command->actor)) {
            throw ActionNotAllowedException::forMessage("Actor may not restore message [{$messageId}].");
        }

        if ($this->currentStatus($locked->message) !== MessageStatus::Hidden) {
            throw ValidationException::withMessages([
                'message_id' => ['The post is not hidden.'],
            ]);
        }

        $restoreTo = $this->restoreTarget($messageId);
        $result = $this->messages->update(
            context: $locked,
            attributes: ['status' => $restoreTo->value],
            expectedRevision: $command->expectedRevision,
        );

        if ($result->code !== 'created' || ! $result->message instanceof Message) {
            throw MessageTransitionException::fromOutcome(
                outcome: $result->code,
                message: "Restore for message [{$messageId}] was rejected [{$result->code}].",
            );
        }

        $this->audit->record(
            messageId: $messageId,
            action: ForumModerationAction::ACTION_RESTORE,
            actorId: $actorId,
            prevStatus: MessageStatus::Hidden->value,
            newStatus: $restoreTo->value,
        );

        // A withheld post leaves (and a restored one rejoins) the reply count, vote sum and accepted bonus of the
        // scores. Rescored now, in this transaction: a score left for the next rerank would still count a post no
        // reader is shown, and its drop afterwards would tell that it existed (ranks are of the stream).
        $this->scores->recompute($this->topics->ofChannel($channelId), current: true);

        $this->announce($result->message, $context, OutboxEvent::MessageRestored, $channelId);

        $context->put(new ModeratedPost($result->message));
        $context->put(new ForumAuditEntry(
            action: AuditAction::Moderate,
            actor: $command->actor,
            target: [
                'channel_id' => $channelId,
                'message_id' => $messageId,
                'action' => 'restore',
            ],
        ));
    }

    private function restoreTarget(string $messageId): MessageStatus
    {
        $prev = $this->auditReads->lastHidePrevStatus($messageId);

        $status = $prev !== null ? MessageStatus::tryFrom($prev) : null;

        // A previously-hidden/pending prior value would re-hide the post, so never restore INTO a hidden-from-stream
        // status — fall back to the visible default.
        if ($status === null || $status->isHiddenFromStream()) {
            return MessageStatus::Sent;
        }

        return $status;
    }

    /**
     * The shared fact of the transition, in the operation's transaction: ids, status, revision and position — never
     * what the post says. A post that was already withheld before a hide was never in the stream, so it is not announced.
     */
    private function announce(Message $message, OperationContext $context, OutboxEvent $event, string $channelId): void
    {
        $id = StoredValue::string($message->getKey());
        $revision = StoredValue::integer($message->getAttribute('revision'));
        $this->events->dispatch($event, [
            'id' => $id,
            'channel_id' => $channelId,
            'status' => $this->currentStatus($message)->value,
            'event_id' => $event->value.':'.$id.':'.$revision,
            '__resource_revision' => $revision,
            '__channel_position' => StoredValue::integer($message->getAttribute('position')),
        ], $context->space()->value);
    }

    private function currentStatus(Message $message): MessageStatus
    {
        $status = $message->getAttribute('status');

        if ($status instanceof MessageStatus) {
            return $status;
        }

        return MessageStatus::tryFrom(is_string($status) ? $status : '') ?? MessageStatus::Sent;
    }
}
