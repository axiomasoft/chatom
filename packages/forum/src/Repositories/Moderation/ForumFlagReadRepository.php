<?php

declare(strict_types=1);

namespace Chatom\Forum\Repositories\Moderation;

use Chatom\Forum\Models\Moderation\ForumFlag;
use Illuminate\Pagination\CursorPaginator;

/**
 * Read side of the forum flag store: the open-flag queue (globally or narrowed to one
 * topic's posts) and the single-flag lookup behind resolve. Opens no transactions and
 * performs no mutations.
 *
 * The queue is the moderator's inbox — only OPEN flags (resolved_at is null) surface;
 * a resolved flag drops out. It is grant-gated at the controller, not here (a
 * repository makes no authorization decision).
 */
final readonly class ForumFlagReadRepository
{
    /**
     * A single flag by id, or null when absent — the existence check behind resolve.
     */
    public function find(string $flagId): ?ForumFlag
    {
        return ForumFlag::query()->whereKey($flagId)->first();
    }

    /**
     * The cursor-paginated OPEN-flag queue, newest first. When $messageIds is given the
     * queue is narrowed to the posts of one topic (the per-topic queue); when null it is
     * the whole open backlog. Cursor-only, stable over (created_at DESC, id DESC).
     *
     * @param  array<int, string>|null  $messageIds
     * @return CursorPaginator<int, ForumFlag>
     */
    public function openQueue(?array $messageIds = null, ?string $cursor = null, int $limit = 50): CursorPaginator
    {
        return ForumFlag::query()
            ->open()
            ->when(
                $messageIds !== null,
                fn ($query) => $query->forMessages($messageIds ?? []),
            )
            ->latest('created_at')
            ->orderByDesc('id')
            ->cursorPaginate(perPage: $limit, cursor: $cursor);
    }

    /**
     * Whether a post currently carries any OPEN flag — the "flagged" badge the topic
     * post list shows a moderator. Batched by the caller via openMessageIds; this is the
     * single-post form.
     */
    public function hasOpenFlag(string $messageId): bool
    {
        return ForumFlag::query()->forMessage($messageId)->open()->exists();
    }

    /**
     * The subset of $messageIds that currently carry an OPEN flag, in ONE batched query
     * — the read-path "flagged" badge for a moderator viewing a topic (no per-post N+1).
     *
     * @param  array<int, string>  $messageIds
     * @return array<int, string>
     */
    public function openMessageIds(array $messageIds): array
    {
        $messageIds = array_values(array_unique(array_filter(
            $messageIds,
            static fn (string $id): bool => $id !== '',
        )));

        if ($messageIds === []) {
            return [];
        }

        return ForumFlag::query()
            ->open()
            ->forMessages($messageIds)
            ->distinct()
            ->pluck('message_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all();
    }
}
