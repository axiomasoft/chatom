<?php

declare(strict_types=1);

namespace Chatom\Forum\Moderation\Internal\Actions;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Audit\Contracts\AuditRecorder;
use Chatom\Audit\Data\AuditRecord;
use Chatom\Audit\Enums\AuditAction;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Errors\Enums\ErrorCode;
use Chatom\Forum\Moderation\Internal\Data\HidePostCommand;
use Chatom\Forum\Moderation\Internal\Models\ForumModerationAction;
use Chatom\Forum\Moderation\Internal\Persistence\ForumFlagStoreRepository;
use Chatom\Forum\Moderation\Internal\Persistence\ForumModerationStoreRepository;
use Chatom\Forum\Moderation\Internal\Services\ForumModerationAuthorization;
use Chatom\Messages\Contracts\MessageTransitions;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Exceptions\MessageTransitionException;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Hides a forum post as a moderator action, atomically:
 *   1. flips the message status to MessageStatus::Hidden (the core moderation gate added
 *      in slice 0) through the space-aware core MessageRepository — never a raw
 *      Model::update, so the write lands in the right per-space schema and stays inside
 *      this transaction;
 *   2. records ONE append-only forum_moderation audit row capturing the transition
 *      (prev_status -> 'hidden'), the actor and the optional reason_code + note;
 *   3. resolves ANY open community flags on the post — a hidden post is dealt with, so
 *      its reports drop out of the moderation queue.
 *
 * The status the post held BEFORE the hide is captured first so restore can revert to
 * it — it is stored on the audit row (prev_status), the single source restore reads.
 *
 * Idempotence: hiding an already-hidden post is rejected with a 422 (there is nothing to
 * hide and re-hiding would corrupt the restore target by recording prev='hidden'). The
 * whole sequence runs in the space transaction so status + audit + flag-resolution move
 * together.
 */
final readonly class HidePostAction
{
    public function __construct(
        private MessageTransitions $messages,
        private ForumModerationStoreRepository $audit,
        private ForumFlagStoreRepository $flags,
        private SpaceDefinitions $spaces,
        private ForumModerationAuthorization $authorization,
        private AuditRecorder $recorder,
    ) {}

    public function execute(HidePostCommand $command): Message
    {
        $messageId = (string) $command->message->getKey();
        $channelId = (string) $command->message->getAttribute('channel_id');
        $actorId = app(ActorDirectory::class)->refOf($command->actor);
        $space = $this->spaces->get(SpaceId::from($this->spaceOf($command->message)));

        $message = app(SpaceTransactions::class)->run(SpaceId::from(($space)->getId()), function () use (
            $command,
            $channelId,
            $messageId,
            $actorId,
            $space,
        ): Message {
            $context = $this->messages->lock(
                channelId: $channelId,
                messageId: $messageId,
                space: $space->getId(),
            );

            if ($context->message === null) {
                throw MessageTransitionException::fromOutcome(
                    outcome: ErrorCode::InvalidIntent->value,
                    message: "Hide for message [{$messageId}] has no live target.",
                );
            }

            if (! $this->authorization->canModerate(channel: $context->channel, actor: $command->actor)) {
                throw ActionNotAllowedException::forMessage("Actor may not hide message [{$messageId}].");
            }

            $prevStatus = $this->currentStatus($context->message);

            if ($prevStatus === MessageStatus::Hidden) {
                throw ValidationException::withMessages([
                    'message_id' => ['The post is already hidden.'],
                ]);
            }

            $result = $this->messages->update(
                context: $context,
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

            if ($result->message === null) {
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
                    resolvedAt: Carbon::now(),
                );
            }

            return $result->message;
        });

        $this->recorder->record(AuditRecord::forActor(
            action: AuditAction::Moderate,
            actor: $command->actor,
            target: [
                'channel_id' => $channelId,
                'message_id' => $messageId,
                'action' => 'hide',
                'reason_code' => $command->reasonCode ?? '',
            ],
            outcome: 'created',
        ));

        return $message;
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

    private function spaceOf(Message $message): string
    {
        $space = $message->chatomSpaceId();

        return $space;
    }
}
