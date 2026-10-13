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
use Chatom\Forum\Moderation\Internal\Data\HidePostCommand;
use Chatom\Forum\Moderation\Internal\Models\ForumModerationAction;
use Chatom\Forum\Moderation\Internal\Persistence\ForumFlagStoreRepository;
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
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\ValidationException;

/**
 * forum.hide-post / Persist: hides a forum post as a moderator action, in the operation's one transaction:
 *   1. flips the message status to MessageStatus::Hidden (the core moderation gate) through the core MessageTransitions
 *      contract — never a raw Model::update, so the write lands in the right per-space schema;
 *   2. records ONE append-only forum_moderation audit row capturing the transition (prev_status -> 'hidden'), the actor
 *      and the optional reason_code + note;
 *   3. resolves ANY open community flags on the post — a hidden post is dealt with, so its reports drop out of the
 *      moderation queue.
 *
 * The status the post held BEFORE the hide is captured first so restore can revert to it — it is stored on the audit
 * row (prev_status), the single source restore reads.
 *
 * Idempotence: hiding an already-hidden post is rejected with a 422 (there is nothing to hide and re-hiding would
 * corrupt the restore target by recording prev='hidden'). The grant is re-checked on the locked row: the Authorize
 * stage ran before the lock, and a role change in between must not slip a hide through.
 */
final readonly class PersistHidePost implements Stage
{
    public function __construct(
        private MessageTransitions $messages,
        private ForumModerationStoreRepository $audit,
        private ForumFlagStoreRepository $flags,
        private ForumModerationAuthorization $authorization,
        private ActorDirectory $actors,
        private RecomputeTopicScoresService $scores,
        private ForumTopicReadRepository $topics,
        private OutboundEventSink $events,
    ) {}

    public function handle(OperationContext $context): void
    {
        $command = $context->command();
        assert($command instanceof HidePostCommand);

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
                message: "Hide for message [{$messageId}] has no live target.",
            );
        }

        if (! $this->authorization->canModerate(channel: $locked->channel, actor: $command->actor)) {
            throw ActionNotAllowedException::forMessage("Actor may not hide message [{$messageId}].");
        }

        $prevStatus = $this->currentStatus($locked->message);

        if ($prevStatus === MessageStatus::Hidden) {
            throw ValidationException::withMessages([
                'message_id' => ['The post is already hidden.'],
            ]);
        }

        $result = $this->messages->update(
            context: $locked,
            attributes: ['status' => MessageStatus::Hidden->value],
            expectedRevision: $command->expectedRevision,
        );

        if (ErrorCode::tryFrom($result->code) !== null) {
            $exception = MessageTransitionException::fromOutcome(
                outcome: $result->code,
                message: "Hide for message [{$messageId}] was rejected [{$result->code}].",
            );

            if ($exception->is(ErrorCode::StaleRevision) || $exception->is(ErrorCode::InvalidIntent)) {
                throw $exception;
            }
        }

        if (! $result->message instanceof Message) {
            throw MessageTransitionException::fromOutcome(
                outcome: ErrorCode::InvalidIntent->value,
                message: "Hide for message [{$messageId}] finished without a row.",
            );
        }

        if ($result->code === 'created') {
            $this->audit->record(
                messageId: $messageId,
                action: ForumModerationAction::ACTION_HIDE,
                actorId: $actorId,
                prevStatus: $prevStatus->value,
                newStatus: MessageStatus::Hidden->value,
                reasonCode: $command->reasonCode,
                note: $command->note,
            );

            $this->flags->resolveAllForMessage(
                messageId: $messageId,
                resolverMemberId: $actorId,
                resolvedAt: Date::now(),
            );
        }

        // A withheld post leaves (and a restored one rejoins) the reply count, vote sum and accepted bonus of the
        // scores. Rescored now, in this transaction: a score left for the next rerank would still count a post no
        // reader is shown, and its drop afterwards would tell that it existed (ranks are of the stream).
        $this->scores->recompute($this->topics->ofChannel($channelId), current: true);

        if (! $prevStatus->isHiddenFromStream()) {
            $this->announce($result->message, $context, OutboxEvent::MessageHidden, $channelId);
        }

        $context->put(new ModeratedPost($result->message));
        $context->put(new ForumAuditEntry(
            action: AuditAction::Moderate,
            actor: $command->actor,
            target: [
                'channel_id' => $channelId,
                'message_id' => $messageId,
                'action' => 'hide',
                'reason_code' => $command->reasonCode ?? '',
            ],
        ));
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
