<?php

declare(strict_types=1);

namespace Chatom\Forum\Search\Internal\Persistence;

use Chatom\Actors\Data\ActorRef;
use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Forum\Search\Internal\Data\ForumSearchQuery;
use Chatom\Forum\Search\Internal\Models\ForumSearchDocument;
use Chatom\Forum\Taxonomy\Internal\Models\ForumTopicTag;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Messages\MessageVisibility;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Support\Collection;

/**
 * Read side of the forum search projection: the portable, faceted, cursor-safe scan
 * over chatom_forum_search_document behind GET /forum/search. Opens no transactions and
 * performs no mutations. It resolves the FORUM space's messages table through the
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
 *
 * SOLVED/ACCEPTED is derived at query time, NOT denormalised: every read LEFT JOINs
 * chatom_forum_topics on channel_id and exposes accepted_message_id as an alias
 * (topic_accepted_message_id). The ?solved filter reads whereNotNull/whereNull on it and
 * the result resource computes the accepted badge from it, so both reflect the CURRENT
 * accepted answer and never go stale after an accept — no accept-time re-projection.
 * The LEFT join is equality-joined on channel_id (no fan-out) and never touches the
 * DOCUMENT-only cursor key.
 */
final readonly class ForumSearchReadRepository
{
    /**
     * The bound on a relevance (top-N) result — relevance is not cursor-paginated, so it
     * returns a single bounded page of the best-ranked posts. Recent-sort pagination is
     * unbounded via the cursor.
     */
    private const int RELEVANCE_LIMIT = 50;

    public function __construct(
        private SpaceDefinitions $spaces,
        private ForumSettings $forumSettings,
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

        $document = (new ForumSearchDocument)->getTable();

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
        $document = (new ForumSearchDocument)->getTable();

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

        $this->applyTopicJoin(builder: $builder);
        $this->applyScope(builder: $builder, query: $query);
        $this->applyTerm(builder: $builder, term: $query->term);
        $this->applyFacets(builder: $builder, query: $query);
        $this->applyVisibility(builder: $builder, visibility: $query->visibility, moderated: $query->moderated);

        return $builder;
    }

    /**
     * LEFT JOIN the forum topics table on the document's channel_id (forum_topics.channel_id
     * is the topic PK) and expose the topic's accepted_message_id as a SELECT alias
     * (topic_accepted_message_id). This is the single query-time source for BOTH the ?solved
     * filter and the per-result "accepted answer" badge, so neither goes stale when a topic
     * is solved after its posts were projected — the accept never re-drives the projection.
     *
     * It is a LEFT join (a doc whose channel has no topic row still appears, treated as
     * not-solved) and it is equality-joined on channel_id, so it never fans out. The
     * document columns are selected explicitly ({document}.*) so hydration stays on the
     * search-document model and the cursor key remains the DOCUMENT's own columns — the
     * join deliberately does NOT touch the (created_at, message_id) cursor ordering.
     *
     * @param  Builder<ForumSearchDocument>  $builder
     */
    private function applyTopicJoin(Builder $builder): void
    {
        $document = (new ForumSearchDocument)->getTable();
        $topics = (new ForumTopic)->getTable();

        $builder
            ->select("{$document}.*")
            ->addSelect("{$topics}.accepted_message_id as topic_accepted_message_id")
            ->leftJoin($topics, "{$topics}.channel_id", '=', "{$document}.channel_id");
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

        $builder->whereIn((new ForumSearchDocument)->getTable().'.channel_id', $query->channelIds);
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

        // A non-backslash escape also works with MySQL's SQL string-literal modes.
        // LOWER(...) keeps the substring fallback case-insensitive across drivers.
        $pattern = '%'.$this->escapeLike($trimmed).'%';

        $builder->whereRaw(
            "LOWER(body_text) LIKE LOWER(?) ESCAPE '!'",
            [$pattern],
        );
    }

    /**
     * Apply the equality/relation facets: category (id), author (id), solved
     * (the topic's accepted_message_id via the query-time topic join) and tag (via the
     * forum_topic_tags pivot on the doc's channel_id). Each is applied only when present,
     * and a facet NEVER changes visibility — it only narrows which posts appear.
     *
     * @param  Builder<ForumSearchDocument>  $builder
     */
    private function applyFacets(Builder $builder, ForumSearchQuery $query): void
    {
        $document = (new ForumSearchDocument)->getTable();
        $topics = (new ForumTopic)->getTable();

        // category_id is qualified to the DOCUMENT: the joined chatom_forum_topics also
        // carries a category_id, so an unqualified reference is ambiguous under the topic
        // join. author_id lives only on the document but is qualified for symmetry. Both
        // go through whereIn (a single-value list) with a fully-qualified column so the
        // qualifier is honoured without tripping larastan's model-column check on where().
        // A resolved-to-nothing category/tag slug is ForumSearchQuery::noMatch(), an
        // impossible id never bound as a real column value — category_id/tag_id are
        // typed per the configured id strategy (uuid/ulid/bigint), so comparing the
        // column to a fixed placeholder string would fail as invalid syntax on a
        // strict column type (e.g. Postgres `uuid`) instead of matching zero rows.
        if ($query->categoryId === ForumSearchQuery::noMatch()) {
            $builder->whereRaw('1 = 0');
        } elseif ($query->categoryId !== null) {
            $builder->whereIn("{$document}.category_id", [$query->categoryId]);
        }

        if ($query->authorId instanceof ActorRef) {
            $builder->whereIn("{$document}.author_type", [$query->authorId->type])->whereIn("{$document}.author_id", [$query->authorId->id]);
        }

        // "solved" is derived from the topic's accepted-answer pointer via the LEFT join
        // (added in applyTopicJoin), NOT a stale denormalised column — so a topic solved
        // AFTER its posts were projected is filtered correctly with no re-projection. A
        // LEFT-joined doc whose channel has no topic row has a NULL pointer → treated as
        // not-solved.
        // The accepted post must be shown to the viewer: one deleted, or pending/hidden for a viewer who cannot
        // moderate, does not make the topic solved (the topic payload hides the pointer the same way).
        if ($query->solved !== null) {
            $accepted = "{$topics}.accepted_message_id";
            $messages = $this->spaceTable('messages');
            $visibility = $query->visibility;
            $shown = static function (\Illuminate\Database\Query\Builder $sub) use ($messages, $accepted, $visibility): void {
                $sub->from($messages, 'accepted_post')->whereColumn('accepted_post.id', $accepted);
                $visibility->constrain($sub, 'accepted_post');
            };

            $query->solved
                ? $builder->whereExists($shown)
                : $builder->whereNotExists($shown);
        }

        if ($query->tagId === ForumSearchQuery::noMatch()) {
            $builder->whereRaw('1 = 0');
        } elseif ($query->tagId !== null) {
            $tagId = $query->tagId;
            $pivot = (new ForumTopicTag)->getTable();

            $builder->whereExists(function (\Illuminate\Database\Query\Builder $sub) use ($pivot, $document, $tagId): void {
                $sub->from($pivot)
                    ->whereColumn("{$pivot}.channel_id", "{$document}.channel_id")
                    ->where("{$pivot}.tag_id", $tagId);
            });
        }
    }

    /**
     * Keep only the posts shown: the live message, not the projection, holds the status and the deletion (the
     * projection is not re-driven on a status flip), so the gate JOINS the forum space's messages table and narrows
     * there. $visibility is what every member is shown; in the channels of $moderated — those the viewer moderates —
     * the withheld posts are shown too, each channel decided by MessageVisibility::forViewer(). The join is
     * equality-joined on message_id, so it never fans out; the SELECT (document columns + the topic alias) is fixed
     * in applyTopicJoin so hydration stays on the search-document model and the cursor key never changes.
     *
     * @param  Builder<ForumSearchDocument>  $builder
     * @param  array<int|string, MessageVisibility>  $moderated  channel id => visibility
     */
    private function applyVisibility(Builder $builder, MessageVisibility $visibility, array $moderated): void
    {
        $document = (new ForumSearchDocument)->getTable();
        $messages = $this->spaceTable('messages');

        $builder->join($messages, "{$messages}.id", '=', "{$document}.message_id");

        $withheld = null;
        $channels = [];

        foreach ($moderated as $channel => $shown) {
            if ($shown->includesWithheld) {
                $withheld ??= $shown;
                $channels[] = (string) $channel;
            }
        }

        if ($withheld === null) {
            $visibility->constrain($builder, $messages);

            return;
        }

        $builder->where(static function (Builder $where) use ($visibility, $withheld, $channels, $messages, $document): void {
            $where->where(static function (Builder $others) use ($visibility, $channels, $messages, $document): void {
                $visibility->constrain($others, $messages);
                $others->whereNotIn("{$document}.channel_id", $channels);
            })->orWhere(static function (Builder $own) use ($withheld, $channels, $messages, $document): void {
                $withheld->constrain($own, $messages);
                $own->whereIn("{$document}.channel_id", $channels);
            });
        });
    }

    /**
     * Escape LIKE wildcards in the user term so a literal `%`/`_` matches itself instead
     * of acting as a wildcard (mirrors DatabaseSearchDriver::escapeLike).
     */
    private function escapeLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }

    /**
     * The physical name of a forum-space table, resolved from the SpaceDefinitions — the
     * single source shared with the provider, the per-space models and the side-table
     * migrations. Resolved lazily at call time so it binds after the registry is built.
     */
    private function spaceTable(string $entity): string
    {
        return $this->spaces
            ->get(SpaceId::from($this->forumSettings->space))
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
