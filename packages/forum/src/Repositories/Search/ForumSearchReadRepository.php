<?php

declare(strict_types=1);

namespace Chatom\Forum\Repositories\Search;

use Chatom\Enums\Messages\MessageStatus;
use Chatom\Forum\Data\Search\ForumSearchQuery;
use Chatom\Forum\Models\Search\ForumSearchDocument;
use Chatom\Forum\Models\Taxonomy\ForumTopicTag;
use Chatom\Panels\PanelRegistry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Support\Collection;

/**
 * Read side of the forum search projection: the portable, faceted, cursor-safe scan
 * over chatom_forum_search_document behind GET /forum/search. Opens no transactions and
 * performs no mutations. It resolves the FORUM panel's messages table through the
 * registry (never a hardcoded ::class) so the visibility join lands in the isolated
 * forum schema.
 *
 * PORTABILITY (the load-bearing design point), driver-detected at query time exactly
 * like ForumRankingReadRepository::lockDirtyChunk and core's DatabaseSearchDriver:
 *   - PostgreSQL: full-text via `search_vector @@ plainto_tsquery('simple', ?)` over
 *     the generated tsvector + GIN index. `sort=relevance` orders by ts_rank as a
 *     bounded top-N (NO cursor — a rank is not a cursor-addressable column).
 *   - sqlite / mysql: a `LOWER(body_text) LIKE LOWER(?) ESCAPE '\'` substring scan —
 *     the SAME escape/lower discipline as DatabaseSearchDriver — and `relevance` is
 *     unavailable, so it FALLS BACK to the cursor-safe `recent` sort.
 *
 * DEFAULT `recent` is ALWAYS cursor-paginated over (created_at DESC, message_id DESC):
 * real, non-null, cursor-addressable columns, stable across pages on every driver. The
 * cursor key is NEVER an orderByRaw or a SELECT alias.
 */
final readonly class ForumSearchReadRepository
{
    /**
     * The bound on a relevance (top-N) result — relevance is not cursor-paginated, so it
     * returns a single bounded page of the best-ranked posts. Recent-sort pagination is
     * unbounded via the cursor.
     */
    private const RELEVANCE_LIMIT = 50;

    public function __construct(
        private PanelRegistry $panels,
    ) {}

    /**
     * The cursor-paginated recent-sort search page (the DEFAULT). Applies the term match
     * (FTS on pgsql, LIKE elsewhere), the facets and the visibility filter, then orders
     * over the real cursor key (created_at DESC, message_id DESC) so paging is stable
     * across drivers and pages. Used for every non-relevance request AND for any
     * relevance request on a non-pgsql driver (relevance falls back to recent there).
     *
     * @return CursorPaginator<int, ForumSearchDocument>
     */
    public function paginate(ForumSearchQuery $query, ?string $cursor, int $limit): CursorPaginator
    {
        $builder = $this->baseQuery($query);

        $document = ForumSearchDocument::TABLE;

        return $builder
            ->orderByDesc("{$document}.created_at")
            ->orderByDesc("{$document}.message_id")
            ->cursorPaginate(perPage: $limit, cursor: $cursor);
    }

    /**
     * The bounded relevance top-N (PostgreSQL only). Orders by ts_rank over the
     * tsvector, tie-broken by the same (created_at, message_id) key, and caps the result
     * — a relevance rank is a computed expression, not a cursor-addressable column, so it
     * is deliberately NOT cursor-paginated (plan: bounded top-N, cursor stays on recent).
     * The caller must only invoke this on pgsql; other drivers use paginate() instead.
     *
     * @return Collection<int, ForumSearchDocument>
     */
    public function relevanceTopN(ForumSearchQuery $query): Collection
    {
        $document = ForumSearchDocument::TABLE;

        /** @var Collection<int, ForumSearchDocument> $results */
        $results = $this->baseQuery($query)
            ->orderByRaw(
                "ts_rank(search_vector, plainto_tsquery('simple', ?)) DESC",
                [$query->term],
            )
            ->orderByDesc("{$document}.created_at")
            ->orderByDesc("{$document}.message_id")
            ->limit(self::RELEVANCE_LIMIT)
            ->get();

        return $results;
    }

    /**
     * Whether the connection can run the PostgreSQL full-text relevance path. Only pgsql
     * carries the generated tsvector + GIN index; every other driver stays on the LIKE
     * scan and the cursor-safe recent sort.
     */
    public function supportsRelevance(): bool
    {
        return $this->driver() === 'pgsql';
    }

    /**
     * The shared query: forum scope + term match + facets + visibility, WITHOUT the
     * ORDER BY (each caller adds its own cursor-safe or relevance order). Kept private so
     * the two read paths cannot diverge on which rows they consider.
     *
     * @return Builder<ForumSearchDocument>
     */
    private function baseQuery(ForumSearchQuery $query): Builder
    {
        $builder = ForumSearchDocument::query();

        $this->applyScope(builder: $builder, query: $query);
        $this->applyTerm(builder: $builder, term: $query->term);
        $this->applyFacets(builder: $builder, query: $query);
        $this->applyVisibility(builder: $builder, includeHidden: $query->includeHidden);

        return $builder;
    }

    /**
     * Narrow the scan to the channels the viewer may see (category-first visibility,
     * resolved upstream by the service): null = unrestricted, an empty list = the viewer
     * may see none (→ empty page). This NEVER widens visibility — it can only restrict
     * the already-forum-scoped documents to the visible subset.
     *
     * @param  Builder<ForumSearchDocument>  $builder
     */
    private function applyScope(Builder $builder, ForumSearchQuery $query): void
    {
        if ($query->channelIds === null) {
            return;
        }

        $builder->whereIn(ForumSearchDocument::TABLE.'.channel_id', $query->channelIds);
    }

    /**
     * Apply the free-text term. On PostgreSQL it is a tsvector match
     * (search_vector @@ plainto_tsquery) that rides the GIN index; on every other driver
     * it degrades to a portable LOWER(body_text) LIKE LOWER(?) ESCAPE '\' substring scan,
     * the same escape/lower discipline core's DatabaseSearchDriver uses. An empty term
     * matches nothing filtered (the whole forum-scoped set), so a facet-only search still
     * works.
     *
     * @param  Builder<ForumSearchDocument>  $builder
     */
    private function applyTerm(Builder $builder, string $term): void
    {
        $trimmed = trim($term);

        if ($trimmed === '') {
            return;
        }

        if ($this->driver() === 'pgsql') {
            $builder->whereRaw(
                "search_vector @@ plainto_tsquery('simple', ?)",
                [$trimmed],
            );

            return;
        }

        // An explicit ESCAPE clause is mandatory (sqlite/pgsql have no default LIKE
        // escape char) and LOWER(...) makes the match portably case-insensitive — the
        // exact discipline of core's DatabaseSearchDriver.
        $pattern = '%'.$this->escapeLike($trimmed).'%';

        $builder->whereRaw(
            'LOWER('.ForumSearchDocument::TABLE.'.body_text) LIKE LOWER(?) ESCAPE \'\\\'',
            [$pattern],
        );
    }

    /**
     * Apply the equality/relation facets: category (id), author (id), solved
     * (is_accepted) and tag (via the forum_topic_tags pivot on the doc's channel_id).
     * Each is applied only when present, and a facet NEVER changes visibility — it only
     * narrows which posts appear.
     *
     * @param  Builder<ForumSearchDocument>  $builder
     */
    private function applyFacets(Builder $builder, ForumSearchQuery $query): void
    {
        $document = ForumSearchDocument::TABLE;

        // category_id / author_id / is_accepted exist ONLY on the search document
        // (the joined messages table carries sender_id/status, never these), so they
        // need no table qualifier even under the visibility join.
        if ($query->categoryId !== null) {
            $builder->where('category_id', $query->categoryId);
        }

        if ($query->authorId !== null) {
            $builder->where('author_id', $query->authorId);
        }

        if ($query->solved !== null) {
            $builder->where('is_accepted', $query->solved);
        }

        if ($query->tagId !== null) {
            $tagId = $query->tagId;
            $pivot = ForumTopicTag::TABLE;

            $builder->whereExists(function ($sub) use ($pivot, $document, $tagId): void {
                $sub->from($pivot)
                    ->whereColumn("{$pivot}.channel_id", "{$document}.channel_id")
                    ->where("{$pivot}.tag_id", $tagId);
            });
        }
    }

    /**
     * Exclude the hidden-from-stream posts (Hidden AND the approval-held Pending) for a
     * non-moderator, keep them for a moderator — consistent with the topic post list
     * (ForumPostReadRepository). The status lives on the live message, not the projection
     * (the projection is not re-driven on a status flip), so the gate JOINS the forum
     * panel's messages table and filters status there. The join is pinned to the document
     * columns for hydration and equality-joined on message_id, so it never fans out or
     * bleeds into the cursor key.
     *
     * @param  Builder<ForumSearchDocument>  $builder
     */
    private function applyVisibility(Builder $builder, bool $includeHidden): void
    {
        $document = ForumSearchDocument::TABLE;
        $messages = $this->panelTable('messages');

        $builder
            ->select("{$document}.*")
            ->join($messages, "{$messages}.id", '=', "{$document}.message_id");

        if ($includeHidden) {
            return;
        }

        $builder->whereNotIn("{$messages}.status", $this->hiddenStatuses());
    }

    /**
     * The message statuses withheld from the public stream — derived from
     * MessageStatus::isHiddenFromStream so a new moderation-gate status is excluded by
     * construction.
     *
     * @return array<int, string>
     */
    private function hiddenStatuses(): array
    {
        return array_values(array_map(
            static fn (MessageStatus $status): string => $status->value,
            array_filter(
                MessageStatus::cases(),
                static fn (MessageStatus $status): bool => $status->isHiddenFromStream(),
            ),
        ));
    }

    /**
     * Escape LIKE wildcards in the user term so a literal `%`/`_` matches itself instead
     * of acting as a wildcard (mirrors DatabaseSearchDriver::escapeLike).
     */
    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    /**
     * The physical name of a forum-panel table, resolved from the PanelRegistry — the
     * single source shared with the provider, the per-panel models and the side-table
     * migrations. Resolved lazily at call time so it binds after the registry is built.
     */
    private function panelTable(string $entity): string
    {
        return $this->panels
            ->get((string) config('forum.panel', 'forum'))
            ->table($entity);
    }

    /**
     * The active connection driver for the search document model, so the term match and
     * relevance availability degrade per driver at query time.
     */
    private function driver(): string
    {
        return (new ForumSearchDocument)->getConnection()->getDriverName();
    }
}
