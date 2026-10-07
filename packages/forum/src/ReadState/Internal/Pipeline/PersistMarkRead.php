<?php

declare(strict_types=1);

namespace Chatom\Forum\ReadState\Internal\Pipeline;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Forum\ReadState\Internal\Data\MarkTopicReadCommand;
use Chatom\Forum\ReadState\Internal\Persistence\ForumReadStateReadRepository;
use Chatom\Forum\ReadState\Internal\Persistence\ForumReadStateStoreRepository;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\ValidationException;

/**
 * forum.mark-read / Persist: advances the reader's read watermark on a topic. The target is an explicit post number
 * (clamped to the topic's latest) or a message id resolved to its ordinal; a message outside the topic is a 422. The
 * watermark only ever moves forward.
 */
final readonly class PersistMarkRead implements Stage
{
    public function __construct(
        private ForumReadStateReadRepository $reads,
        private ForumReadStateStoreRepository $store,
        private ActorDirectory $actors,
    ) {}

    public function handle(OperationContext $context): void
    {
        $command = $context->command();
        assert($command instanceof MarkTopicReadCommand);

        $channelId = StoredValue::string($command->channel->getKey());

        $context->put($this->store->advanceWatermark(
            memberId: $this->actors->refOf($command->reader),
            channelId: $channelId,
            postNumber: $this->resolvePostNumber(command: $command, channelId: $channelId),
            readAt: Date::now(),
        ));
    }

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
