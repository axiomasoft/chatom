<?php

declare(strict_types=1);

namespace Chatom\Forum\Repositories\Topics;

use Chatom\Forum\Models\Topics\ForumTopic;
use Illuminate\Contracts\Pagination\CursorPaginator;

/**
 * Read side of the forum topic store: slug/key lookups and the filtered topic list
 * for the HTTP read path. Opens no transactions and performs no mutations. The post
 * list of a single topic is NOT read here — it flows through core's
 * MessageService::history (the channel message history), so the forum never
 * duplicates the cursor-pagination read.
 */
final readonly class ForumTopicReadRepository
{
    /**
     * The topic for a public slug, or null when absent. The canonical read key
     * for GET /forum/topics/{slug}.
     */
    public function findBySlug(string $slug): ?ForumTopic
    {
        return ForumTopic::query()->withSlug($slug)->first();
    }

    /**
     * Whether a slug is already taken — used by the slug-derivation step to keep
     * the unique constraint satisfied before insert.
     */
    public function slugExists(string $slug): bool
    {
        return ForumTopic::query()->withSlug($slug)->exists();
    }

    /**
     * The cursor-paginated topic list behind GET /forum/topics, in latest order
     * (newest first; hot/top arrives in a later slice). Optionally narrowed to a
     * category and/or a tag.
     *
     * Filtering by category/tag changes WHICH topics appear; it does NOT change
     * VISIBILITY — category-first security keeps the visibility decision on the
     * category ACL, and a tag never gates who may SEE a topic. The tags relation is
     * eager-loaded so the resource renders applied tags without an N+1.
     *
     * @return CursorPaginator<int, ForumTopic>
     */
    public function list(
        ?string $categoryId = null,
        ?string $tagId = null,
        ?string $cursor = null,
        ?int $limit = null,
    ): CursorPaginator {
        $query = ForumTopic::query()->with('tags');

        if ($categoryId !== null) {
            $query->inCategory($categoryId);
        }

        if ($tagId !== null) {
            $query->withTag($tagId);
        }

        return $query
            ->orderByDesc('created_at')
            ->orderByDesc('channel_id')
            ->cursorPaginate(perPage: $limit ?? 20, cursor: $cursor);
    }
}
