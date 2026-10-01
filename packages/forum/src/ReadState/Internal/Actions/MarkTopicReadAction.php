<?php

declare(strict_types=1);

namespace Chatom\Forum\ReadState\Internal\Actions;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Forum\Internal\Services\ForumCompanionContext;
use Chatom\Forum\ReadState\Internal\Data\MarkTopicReadCommand;
use Chatom\Forum\ReadState\Internal\Models\ForumTopicUserState;
use Chatom\Forum\ReadState\Internal\Persistence\ForumReadStateReadRepository;
use Chatom\Forum\ReadState\Internal\Persistence\ForumReadStateStoreRepository;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Advances a viewer's read watermark on a topic FORWARD-ONLY and race-safely, then
 * returns the resulting state row.
 *
 * The target position is EITHER an explicit post_number OR a message_id resolved to
 * its ordinal within the topic (space-aware). A message_id that does not belong to the
 * topic is a 422 (a client cannot mark a foreign post read on this topic). The
 * resolved ordinal is clamped to the topic's current latest post so a client cannot
 * push the watermark past the last real post.
 *
 * Forward-only + race-safety are the store repository's job (an atomic conditional
 * UPDATE keyed on the composite PK, never a read-then-write): this Action resolves the
 * target, stamps last_read_at = now, and runs the advance inside one DB::transaction so
 * a failure rolls back cleanly.
 */
final readonly class MarkTopicReadAction
{
    public function __construct(
        private ForumReadStateReadRepository $reads,
        private ForumReadStateStoreRepository $store,
        private ForumCompanionContext $context,
    ) {}

    public function execute(MarkTopicReadCommand $command): ForumTopicUserState
    {
        $channelId = (string) $command->channel->getKey();
        $memberId = app(ActorDirectory::class)->refOf($command->reader);

        $postNumber = $this->resolvePostNumber(command: $command, channelId: $channelId);

        $now = Carbon::now();

        return app(SpaceTransactions::class)->run(SpaceId::from(($this->context->space())->getId()), fn (): ForumTopicUserState => $this->store->advanceWatermark(
            memberId: $memberId,
            channelId: $channelId,
            postNumber: $postNumber,
            readAt: $now,
        ));
    }

    /**
     * Resolve the target post ordinal from the command. A message_id is resolved to its
     * ordinal within the topic and REJECTED (422) when it does not belong to the topic.
     * An explicit post_number is clamped into [0, latest] so a client cannot push the
     * watermark past the last real post (nor below zero).
     *
     * @throws ValidationException
     */
    private function resolvePostNumber(MarkTopicReadCommand $command, string $channelId): int
    {
        if ($command->messageId !== null) {
            $ordinal = $this->reads->postNumberOf(channelId: $channelId, messageId: $command->messageId);

            if ($ordinal === null) {
                throw ValidationException::withMessages([
                    'message_id' => ['The given message does not belong to this topic.'],
                ]);
            }

            return $ordinal;
        }

        $latest = $this->reads->latestPostNumber(channelId: $channelId);

        return max(0, min((int) $command->postNumber, $latest));
    }
}
