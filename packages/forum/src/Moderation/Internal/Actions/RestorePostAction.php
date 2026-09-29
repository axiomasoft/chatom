<?php

declare(strict_types=1);

namespace Chatom\Forum\Moderation\Internal\Actions;

use Chatom\Audit\Contracts\AuditRecorder;
use Chatom\Audit\Data\AuditRecord;
use Chatom\Audit\Enums\AuditAction;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Errors\Enums\ErrorCode;
use Chatom\Forum\Moderation\Internal\Data\RestorePostCommand;
use Chatom\Forum\Moderation\Internal\Models\ForumModerationAction;
use Chatom\Forum\Moderation\Internal\Persistence\ForumModerationReadRepository;
use Chatom\Forum\Moderation\Internal\Persistence\ForumModerationStoreRepository;
use Chatom\Forum\Moderation\Internal\Services\ForumModerationAuthorization;
use Chatom\Messages\Contracts\MessageTransitions;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Exceptions\MessageTransitionException;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Validation\ValidationException;

/**
 * Restores a hidden forum post as a moderator action, atomically:
 *   1. flips the message status BACK to the value it held before it was hidden, read
 *      from the latest hide audit row's prev_status (so a post hidden from 'read' comes
 *      back 'read', not a hardcoded default); when no prior value is on record it falls
 *      back to Sent — the normal visible default;
 *   2. records ONE append-only forum_moderation audit row capturing the reverse
 *      transition ('hidden' -> the restored value) and the actor.
 *
 * Idempotence / guard: restoring a post that is NOT hidden is a 422 (there is nothing to
 * restore). The restore does NOT re-open the flags the hide resolved — a resolved report
 * stays resolved; a fresh flag is a fresh report. The whole sequence runs in the
 * space transaction so status + audit move together.
 */
final readonly class RestorePostAction
{
    public function __construct(
        private MessageTransitions $messages,
        private ForumModerationStoreRepository $audit,
        private ForumModerationReadRepository $auditReads,
        private ForumModerationAuthorization $authorization,
        private SpaceDefinitions $spaces,
        private AuditRecorder $recorder,
    ) {}

    public function execute(RestorePostCommand $command): Message
    {
        $messageId = (string) $command->message->getKey();
        $channelId = (string) $command->message->getAttribute('channel_id');
        $actorId = (string) $command->actor->getChatomId();
        $spaceValue = $command->message->getAttribute('space');
        $space = $this->spaces->get(SpaceId::from(is_string($spaceValue) && $spaceValue !== '' ? $spaceValue : 'default'));

        $message = app(SpaceTransactions::class)->run(SpaceId::from(($space)->getId()), function () use ($command, $messageId, $channelId, $actorId, $space): Message {
            $context = $this->messages->lock(
                channelId: $channelId,
                messageId: $messageId,
                space: $space->getId(),
            );

            if ($context->message === null) {
                throw MessageTransitionException::fromOutcome(
                    outcome: ErrorCode::InvalidIntent->value,
                    message: "Restore for message [{$messageId}] has no live target.",
                );
            }

            if (! $this->authorization->canModerate(channel: $context->channel, actor: $command->actor)) {
                throw ActionNotAllowedException::forMessage("Actor may not restore message [{$messageId}].");
            }

            if ($this->currentStatus($context->message) !== MessageStatus::Hidden) {
                throw ValidationException::withMessages([
                    'message_id' => ['The post is not hidden.'],
                ]);
            }

            $restoreTo = $this->restoreTarget($messageId);
            $result = $this->messages->update(
                context: $context,
                attributes: ['status' => $restoreTo->value],
                expectedRevision: $command->expectedRevision,
            );

            if ($result->code !== 'created' || $result->message === null) {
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

            return $result->message;
        });

        $this->recorder->record(AuditRecord::forActor(
            action: AuditAction::Moderate,
            actor: $command->actor,
            target: [
                'channel_id' => $channelId,
                'message_id' => $messageId,
                'action' => 'restore',
            ],
            outcome: 'created',
        ));

        return $message;
    }

    /**
     * The status a restore reverts to: the prev_status of the most recent hide, or Sent
     * when the post has no hide on record (the normal visible default).
     */
    private function restoreTarget(string $messageId): MessageStatus
    {
        $prev = $this->auditReads->lastHidePrevStatus($messageId);

        $status = $prev !== null ? MessageStatus::tryFrom($prev) : null;

        // A previously-hidden/pending prior value would re-hide the post, so never
        // restore INTO a hidden-from-stream status — fall back to the visible default.
        if ($status === null || $status->isHiddenFromStream()) {
            return MessageStatus::Sent;
        }

        return $status;
    }

    /**
     * The post's current status as a MessageStatus — cast when the model already casts
     * it, otherwise parsed from the raw string, defaulting to Sent when unset.
     */
    private function currentStatus(Message $message): MessageStatus
    {
        $status = $message->getAttribute('status');

        if ($status instanceof MessageStatus) {
            return $status;
        }

        return MessageStatus::tryFrom(is_string($status) ? $status : '') ?? MessageStatus::Sent;
    }
}
