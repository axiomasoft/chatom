<?php

declare(strict_types=1);

namespace Chatom\Forum\Topics\Internal\Persistence;

use Chatom\Channels\Models\Channel;
use Chatom\Forum\Ranking\Internal\Enums\ForumFeedSort;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Members\Models\ChannelMember;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\CursorPaginator;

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
     * Sentinel passed by the controller for a ?category=/?tag= slug that resolved to
     * nothing: it must yield an empty page, never a widened (unfiltered) one. It is
     * never bound as a real column value — category_id/channel_id are typed per the
     * configured id strategy (uuid/ulid/bigint), so a fixed placeholder string would
     * fail as invalid syntax on a strict column type (e.g. Postgres `uuid`) instead of
     * simply matching zero rows. list() intercepts it and applies an always-false
     * predicate instead of comparing the column to this string.
     */
    public const string NO_MATCH = '__chatom_forum_topics_no_match__';

    /**
     * The topic for a public slug, or null when absent. The canonical read key
     * for GET /forum/topics/{slug}.
     */
    public function findBySlug(string $slug): ?ForumTopic
    {
        return ForumTopic::query()->withSlug($slug)->first();
    }

    /**
     * The topic for its channel id (the topic's shared PK), or null when absent — the
     * existence check behind a topic subscription target, whose target_id is the
     * topic's channel id.
     */
    public function findByChannelId(string $channelId): ?ForumTopic
    {
        $topic = new ForumTopic;

        return $topic->acceptsChatomKey($channelId) ? $topic->newQuery()->whereKey($channelId)->first() : null;
    }

    /**
     * The channel row as committed now, read FOR UPDATE: a plain read answers from the transaction's snapshot and may
     * miss a change committed since. Null when the row is gone.
     */
    public function lockCurrentChannel(Channel $channel): ?Channel
    {
        return $channel->newQuery()->whereKey($channel->getKey())->lockForUpdate()->first();
    }

    /**
     * The topics of these channels (at most one per id) — the set a score recompute takes.
     *
     * @return Collection<int, ForumTopic>
     */
    public function ofChannel(string $channelId): Collection
    {
        $topic = $this->findByChannelId($channelId);

        return new Collection($topic instanceof ForumTopic ? [$topic] : []);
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
     * The cursor-paginated topic list behind GET /forum/topics. Optionally narrowed to
     * a category and/or a tag, and ordered by ?sort=hot|top|latest|new — or, when no
     * sort is given, by the UNCHANGED default (created_at DESC), so the pre-ranking
     * behaviour is preserved.
     *
     * Filtering by category/tag changes WHICH topics appear; it does NOT change
     * VISIBILITY — category-first security keeps the visibility decision on the
     * category ACL, and a tag never gates who may SEE a topic. The tags relation is
     * eager-loaded so the resource renders applied tags without an N+1.
     *
     * Every sort orders over REAL, non-null, cursor-addressable columns on
     * forum_topics (hot_score/top_score default 0, created_at NOT NULL) — or the joined
     * channels.last_message_at for latest — with channel_id (the PK) as the stable
     * tie-break, so the cursor is portable across PostgreSQL/MySQL/SQLite and never
     * skips or duplicates a row across pages. NEVER an orderByRaw or a SELECT alias as
     * the cursor key.
     *
     * @param  Builder<ChannelMember>|list<string>|null  $channelIds
     * @return CursorPaginator<int, ForumTopic>
     */
    public function list(
        ?string $categoryId = null,
        ?string $tagId = null,
        ?ForumFeedSort $sort = null,
        ?string $cursor = null,
        ?int $limit = null,
        Builder|array|null $channelIds = null,
    ): CursorPaginator {
        $query = ForumTopic::query()->with('tags');

        // The topic channels the viewer may view (the HTTP layer's viewable set): the feed lists no topic its viewer
        // could not open. Null leaves it unbounded for internal callers.
        if ($channelIds !== null) {
            $query->whereIn($query->qualifyColumn('channel_id'), $channelIds);
        }

        if ($categoryId === self::NO_MATCH) {
            $query->whereRaw('1 = 0');
        } elseif ($categoryId !== null) {
            $query->inCategory($categoryId);
        }

        if ($tagId === self::NO_MATCH) {
            $query->whereRaw('1 = 0');
        } elseif ($tagId !== null) {
            $query->withTag($tagId);
        }

        $this->applySort(query: $query, sort: $sort);

        return $query->cursorPaginate(perPage: $limit ?? 20, cursor: $cursor);
    }

    /**
     * Order the feed by the requested sort over REAL, non-null, cursor-addressable
     * columns ON forum_topics, with channel_id (the PK) as a stable tie-break, so the
     * cursor is portable across PostgreSQL/MySQL/SQLite and never skips or duplicates a
     * row across pages. Absent/unknown sort keeps the current default (created_at DESC).
     *
     * latest deliberately orders by the topic's OWN updated_at rather than joining
     * channels.last_message_at: the cursor paginator reads the order-column value FROM
     * the result row to build the cursor, so a joined column that is not a plain
     * forum_topics attribute would need a SELECT alias — which is exactly the
     * PG/MySQL-breaking cursor key the plan forbids. updated_at is a real forum_topics
     * column that moves on every topic-row write (the needs_rerank flip on a new
     * post/vote, the rerank score write, accept), so it tracks activity while keeping
     * the cursor on a native column (plan §ranking sanctions "channels.last_message_at
     * OR topic updated_at").
     *
     * @param  Builder<ForumTopic>  $query
     */
    private function applySort(Builder $query, ?ForumFeedSort $sort): void
    {
        $topics = (new ForumTopic)->getTable();

        match ($sort) {
            ForumFeedSort::Hot => $query
                ->orderByDesc("{$topics}.hot_rank_key")
                ->orderByDesc("{$topics}.channel_id"),
            ForumFeedSort::Top => $query
                ->orderByDesc("{$topics}.top_rank_key")
                ->orderByDesc("{$topics}.channel_id"),
            ForumFeedSort::Latest => $query
                ->orderByDesc("{$topics}.updated_at")
                ->orderByDesc("{$topics}.channel_id"),
            default => $query
                ->orderByDesc("{$topics}.created_at")
                ->orderByDesc("{$topics}.channel_id"),
        };
    }
}
