<?php

declare(strict_types=1);

namespace Chatom\Forum\Actions\Moderation;

use Chatom\Contracts\Messages\MessageRepository;
use Chatom\Enums\Messages\MessageStatus;
use Chatom\Forum\Data\Moderation\RestorePostCommand;
use Chatom\Forum\Models\Moderation\ForumModerationAction;
use Chatom\Forum\Repositories\Moderation\ForumModerationReadRepository;
use Chatom\Forum\Repositories\Moderation\ForumModerationStoreRepository;
use Chatom\Models\Messages\Message;
use Illuminate\Support\Facades\DB;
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
 * stays resolved; a fresh flag is a fresh report. The whole sequence runs in one
 * DB::transaction so status + audit move together.
 */
final readonly class RestorePostAction
{
    public function __construct(
        private MessageRepository $messages,
        private ForumModerationStoreRepository $audit,
        private ForumModerationReadRepository $auditReads,
    ) {}

    public function execute(RestorePostCommand $command): Message
    {
        if ($this->currentStatus($command->message) !== MessageStatus::Hidden) {
            throw ValidationException::withMessages([
                'message_id' => ['The post is not hidden.'],
            ]);
        }

        $messageId = (string) $command->message->getKey();
        $actorId = (string) $command->actor->getChatomId();
        $restoreTo = $this->restoreTarget($messageId);

        return DB::transaction(function () use ($command, $messageId, $actorId, $restoreTo): Message {
            $message = $this->messages->update(
                message: $command->message,
                attributes: ['status' => $restoreTo],
            );

            $this->audit->record(
                messageId: $messageId,
                action: ForumModerationAction::ACTION_RESTORE,
                actorId: $actorId,
                prevStatus: MessageStatus::Hidden->value,
                newStatus: $restoreTo->value,
            );

            return $message;
        });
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
