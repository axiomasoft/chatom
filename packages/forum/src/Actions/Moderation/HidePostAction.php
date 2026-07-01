<?php

declare(strict_types=1);

namespace Chatom\Forum\Actions\Moderation;

use Chatom\Contracts\Messages\MessageRepository;
use Chatom\Enums\Messages\MessageStatus;
use Chatom\Forum\Data\Moderation\HidePostCommand;
use Chatom\Forum\Models\Moderation\ForumModerationAction;
use Chatom\Forum\Repositories\Moderation\ForumFlagStoreRepository;
use Chatom\Forum\Repositories\Moderation\ForumModerationStoreRepository;
use Chatom\Models\Messages\Message;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Hides a forum post as a moderator action, atomically:
 *   1. flips the message status to MessageStatus::Hidden (the core moderation gate added
 *      in slice 0) through the panel-aware core MessageRepository — never a raw
 *      Model::update, so the write lands in the right per-panel schema and stays inside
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
 * whole sequence runs in one DB::transaction so status + audit + flag-resolution move
 * together.
 */
final readonly class HidePostAction
{
    public function __construct(
        private MessageRepository $messages,
        private ForumModerationStoreRepository $audit,
        private ForumFlagStoreRepository $flags,
    ) {}

    public function execute(HidePostCommand $command): Message
    {
        $prevStatus = $this->currentStatus($command->message);

        if ($prevStatus === MessageStatus::Hidden) {
            throw ValidationException::withMessages([
                'message_id' => ['The post is already hidden.'],
            ]);
        }

        $messageId = (string) $command->message->getKey();
        $actorId = (string) $command->actor->getChatomId();

        return DB::transaction(function () use ($command, $messageId, $actorId, $prevStatus): Message {
            $message = $this->messages->update(
                message: $command->message,
                attributes: ['status' => MessageStatus::Hidden],
            );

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

            return $message;
        });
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
