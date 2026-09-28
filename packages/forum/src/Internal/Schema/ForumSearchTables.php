<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Schema;

use Chatom\Forum\Search\Internal\Models\ForumSearchDocument;
use Chatom\Schema\Contracts\IdStrategy;
use Chatom\Schema\IdStrategyResolver;
use Chatom\Spaces\Panel;
use Illuminate\Database\Schema\Blueprint;

/**
 * The single source of truth for the forum search projection table
 * (`chatom_forum_search_document`) — the DENORMALISED, one-row-per-post index the
 * forum search endpoint scans. Mirrors core's PanelTablesBuilder and the forum's
 * ForumTables / ForumVoteTables: the migration stays a one-liner and the column shape
 * lives here, parameterised by the panel's IdStrategy so message_id / channel_id /
 * category_id / author_id match the messages / channels / actor key types
 * (uuid7 | ulid | bigint).
 *
 * The document is denormalised on purpose (plan §notif_search_seo: "materialized
 * search_document … SQL faceting"): body plus the facet columns (channel, category,
 * author) all live on one row, so a query is a single scan with the facets present —
 * no join fan-out per result. The "solved"/accepted state is deliberately NOT
 * denormalised here: it is derived at query time from a LEFT JOIN to chatom_forum_topics
 * (accepted_message_id) so it never goes stale when a topic is solved after its posts
 * were projected — the read repository owns that join.
 *
 * PORTABILITY (the load-bearing design point):
 *   - On EVERY driver the row carries body_text (plain TEXT), which the LIKE/lower()
 *     scan matches. This is the path the SQLite test suite exercises.
 *   - On PostgreSQL ONLY, a generated tsvector column (search_vector) plus a GIN index
 *     are added on top, so production runs weighted FTS (plainto_tsquery) instead of a
 *     substring scan. The tsvector/GIN is guarded by a driver check — it is NEVER
 *     created on sqlite/mysql, which stay on the body_text LIKE path.
 */
final class ForumSearchTables
{
    public function createSearchTable(Panel $panel): void
    {
        ForumSchemaConnection::schema()->create(ForumSearchDocument::TABLE, function (Blueprint $table) use ($panel): void {
            $this->defineSearchDocument(table: $table, panel: $panel);
        });

        // PostgreSQL-only: add the FTS column + GIN index on top of the portable
        // body_text baseline. Guarded so sqlite/mysql never see it (they use LIKE).
        $this->addPostgresFullTextIndex(panel: $panel);
    }

    public function dropSearchTable(): void
    {
        ForumSchemaConnection::schema()->dropIfExists(ForumSearchDocument::TABLE);
    }

    /**
     * Columns of chatom_forum_search_document — one row per forum post:
     *   - message_id  (reference, PK) the indexed post; cascade FK to the forum
     *                 panel's messages table so the doc dies with its post
     *   - channel_id  (reference) the topic channel — the forum-scope facet
     *   - category_id (reference, nullable) the topic's placement category (facet)
     *   - author_id   (actor) the post's sender (author facet)
     *   - body_text   (TEXT) the post's derived plaintext body — the portable
     *                 LIKE/FTS match column
     *   - created_at  the post's creation time — the cursor-addressable recency key
     *
     * There is deliberately NO is_accepted column: the "solved" facet and the accepted
     * badge are derived at query time from a LEFT JOIN to chatom_forum_topics, so they
     * reflect the CURRENT accepted answer without an accept-time re-projection.
     *
     * created_at (not timestamps()) is the sole time column: it is a real, non-null,
     * cursor-addressable key so the default recent sort paginates stably.
     */
    public function defineSearchDocument(Blueprint $table, Panel $panel): void
    {
        $ids = $this->ids(panel: $panel);

        $ids->reference(table: $table, column: 'message_id');
        $ids->reference(table: $table, column: 'channel_id');
        $ids->reference(table: $table, column: 'category_id', nullable: true);
        $ids->actor(table: $table, column: 'author_id');

        $table->text('body_text');
        $table->timestamp('created_at')->nullable();

        $table->primary('message_id');

        // Facet-scan indexes over the real columns. The (channel_id, created_at,
        // message_id) index matches the default recent-sort scope + cursor key; the
        // category/author indexes back the equality facets.
        $table->index(['channel_id', 'created_at', 'message_id'], 'chatom_forum_search_recent_idx');
        $table->index('category_id', 'chatom_forum_search_category_idx');
        $table->index('author_id', 'chatom_forum_search_author_idx');

        // FK to the FORUM panel's messages table (forum_messages), resolved from the
        // panel — never the default-panel Config::table('messages'). SQLite cannot
        // reference the panel-bound table out of band, so the relation is app-enforced
        // there (the projection listener only ever writes for a real post).
        if (ForumSchemaConnection::schema()->getConnection()->getDriverName() !== 'sqlite') {
            $table->foreign('message_id')
                ->references('id')
                ->on($panel->table('messages'))
                ->cascadeOnDelete();
        }
    }

    /**
     * PostgreSQL-ONLY: add a stored generated tsvector column (search_vector) over
     * body_text and a GIN index on it, so production search runs weighted FTS
     * (plainto_tsquery @@ search_vector) instead of a substring scan. Everything here
     * is raw pgsql DDL and is skipped on every other driver — sqlite/mysql keep only
     * the portable body_text column and match it with LIKE/lower().
     *
     * The 'simple' text-search config is used (no language stemming) so the index is
     * deterministic and language-agnostic for a mixed-locale forum; a host may swap it
     * for a language config in a later tuning pass.
     */
    private function addPostgresFullTextIndex(Panel $panel): void
    {
        if (ForumSchemaConnection::schema()->getConnection()->getDriverName() !== 'pgsql') {
            return;
        }

        $table = ForumSearchDocument::TABLE;

        ForumSchemaConnection::connection()->statement(
            "ALTER TABLE {$table} ADD COLUMN search_vector tsvector "
            ."GENERATED ALWAYS AS (to_tsvector('simple', coalesce(body_text, ''))) STORED",
        );

        ForumSchemaConnection::connection()->statement(
            "CREATE INDEX chatom_forum_search_vector_idx ON {$table} USING GIN (search_vector)",
        );
    }

    private function ids(Panel $panel): IdStrategy
    {
        return app(IdStrategyResolver::class)->resolve($panel->idStrategyKey());
    }
}
