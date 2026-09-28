<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Schema;

use Chatom\Forum\Votes\Internal\Models\ForumMessageVote;
use Chatom\Forum\Votes\Internal\Models\ForumMessageVoteStat;
use Chatom\Schema\Contracts\IdStrategy;
use Chatom\Schema\IdStrategyResolver;
use Chatom\Spaces\Panel;
use Illuminate\Database\Schema\Blueprint;

/**
 * The single source of truth for the forum vote tables — the dedicated up/down vote
 * store (`chatom_forum_message_votes`) and its recomputed aggregate
 * (`chatom_forum_message_vote_stats`). Mirrors core's PanelTablesBuilder, poll's
 * PollTables and the forum's ForumTables: the migration stays a one-liner and the
 * column shape lives here, parameterised by the panel's IdStrategy so message_id /
 * member_id match the messages / actor key type (uuid7 | ulid | bigint).
 *
 * Votes are a DEDICATED table, NOT two reserved emoji reactions (plan: "Votes-as-
 * emoji → dedicated vote table"). One row per (post, voter) keeps the
 * one-vote-per-user rule a database constraint, and the stats sidecar holds the
 * Wilson-ranked aggregate recomputed in the vote transaction.
 */
final class ForumVoteTables
{
    public function createVoteTables(Panel $panel): void
    {
        $this->createVotesTable(panel: $panel);
        $this->createVoteStatsTable(panel: $panel);
    }

    public function dropVoteTables(): void
    {
        ForumSchemaConnection::schema()->dropIfExists(ForumMessageVoteStat::TABLE);
        ForumSchemaConnection::schema()->dropIfExists(ForumMessageVote::TABLE);
    }

    /**
     * Columns of chatom_forum_message_votes — the per-voter ballot:
     *   - message_id (reference) the voted post (Message key type)
     *   - member_id  (actor)     the voter (Chatable key type)
     *   - vote       (smallInteger) +1 (up) or -1 (down); a value of 0 NEVER persists
     *                              (it clears the row), so a present row is always a
     *                              live vote
     *   - timestamps
     *   - primary (message_id, member_id) one row per (post, voter): the
     *                              one-vote-per-user rule as a DB constraint, the
     *                              unique key the race-safe upsert targets
     *   - index (member_id, message_id) the batched read-path own-vote lookup
     *                              (whereIn message_id × member_id = viewer)
     *
     * FK on message_id is added on a real RDBMS; SQLite cannot reference the
     * panel-bound messages table out of band, so the relation is app-enforced there.
     */
    public function defineVotes(Blueprint $table, Panel $panel): void
    {
        $ids = $this->ids(panel: $panel);

        $ids->reference(table: $table, column: 'message_id');
        $ids->actor(table: $table, column: 'member_id');

        $table->smallInteger('vote');
        $table->timestamps();

        $table->primary(['message_id', 'member_id']);
        $table->index(['member_id', 'message_id']);

        // FK to the FORUM panel's messages table (forum_messages), resolved from the
        // panel — never the default-panel Config::table('messages') (chatom_messages).
        if (ForumSchemaConnection::schema()->getConnection()->getDriverName() !== 'sqlite') {
            $table->foreign('message_id')
                ->references('id')
                ->on($panel->table('messages'))
                ->cascadeOnDelete();
        }
    }

    /**
     * Columns of chatom_forum_message_vote_stats — the recomputed aggregate, one row
     * per voted post (message_id PK), recomputed FROM the vote rows inside the vote
     * transaction (never incremented blindly, so it cannot drift):
     *   - up_count / down_count counts of +1 / -1 rows
     *   - score      up_count - down_count
     *   - wilson     80% lower bound (z=1.281551565545), the comment-best sort key
     *   - controversy nullable; reserved for a later ranking slice
     *   - last_vote_at the most recent ballot's timestamp
     *   - needs_rerank set true on every vote so a queued reranker can pick dirty rows
     */
    public function defineVoteStats(Blueprint $table, Panel $panel): void
    {
        $ids = $this->ids(panel: $panel);

        $ids->reference(table: $table, column: 'message_id');

        $table->integer('up_count')->default(0);
        $table->integer('down_count')->default(0);
        $table->integer('score')->default(0);
        $table->double('wilson')->default(0);
        $table->double('controversy')->nullable();
        $table->timestamp('last_vote_at')->nullable();
        $table->boolean('needs_rerank')->default(false);
        $table->timestamps();

        $table->primary('message_id');
        $table->index('wilson');

        // FK to the FORUM panel's messages table (forum_messages), resolved from the
        // panel — never the default-panel Config::table('messages') (chatom_messages).
        if (ForumSchemaConnection::schema()->getConnection()->getDriverName() !== 'sqlite') {
            $table->foreign('message_id')
                ->references('id')
                ->on($panel->table('messages'))
                ->cascadeOnDelete();
        }
    }

    private function createVotesTable(Panel $panel): void
    {
        ForumSchemaConnection::schema()->create(ForumMessageVote::TABLE, function (Blueprint $table) use ($panel): void {
            $this->defineVotes(table: $table, panel: $panel);
        });
    }

    private function createVoteStatsTable(Panel $panel): void
    {
        ForumSchemaConnection::schema()->create(ForumMessageVoteStat::TABLE, function (Blueprint $table) use ($panel): void {
            $this->defineVoteStats(table: $table, panel: $panel);
        });
    }

    private function ids(Panel $panel): IdStrategy
    {
        return app(IdStrategyResolver::class)->resolve($panel->idStrategyKey());
    }
}
