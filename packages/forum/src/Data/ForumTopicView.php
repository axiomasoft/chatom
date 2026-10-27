<?php

declare(strict_types=1);

namespace Chatom\Forum\Data;

use Chatom\Attributes\Api;
use Chatom\Channels\Data\ChannelId;
use Chatom\Messages\Data\MessageId;
use DateTimeImmutable;
use InvalidArgumentException;

#[Api(since: '1.0')]
final readonly class ForumTopicView
{
    /** @param list<string> $tagIds */
    public function __construct(
        public ChannelId $id,
        public string $slug,
        public string $title,
        public string $forumMode,
        public ?string $categoryId,
        public array $tagIds,
        public ?MessageId $firstMessageId,
        public ?MessageId $acceptedMessageId,
        public int $viewCount,
        public ?DateTimeImmutable $pinnedAt,
        public ?DateTimeImmutable $closedAt,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
        public ForumTopicViewerState $viewerState,
    ) {
        self::validateTags($tagIds);
    }

    private static function validateTags(mixed $tagIds): void
    {
        if (! is_array($tagIds) || ! array_is_list($tagIds) || array_any($tagIds, static fn (mixed $id): bool => ! is_string($id))) {
            throw new InvalidArgumentException('Forum topic tag IDs must be a list of strings.');
        }
    }
}
