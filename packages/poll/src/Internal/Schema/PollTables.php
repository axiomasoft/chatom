<?php

declare(strict_types=1);

namespace Chatom\Poll\Internal\Schema;

use Chatom\Poll\Internal\Models\PollVote;
use Chatom\Poll\Models\Internal\PollExtension;
use Chatom\Schema\Contracts\IdStrategy;
use Chatom\Schema\IdStrategyResolver;
use Chatom\Spaces\Space;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The single source of truth for the poll package's OWN sibling table — the
 * per-ballot `chatom_poll_votes` (the poll INSTANCE table, chatom_poll_extensions,
 * is built by core's SpaceTablesBuilder::createExtensionTable). It mirrors core's
 * SpaceTablesBuilder: the migration stays a one-liner and the column shape lives
 * here, parameterised by the space's IdStrategy so the keys match the rest of the
 * space schema (uuid7 | ulid | bigint).
 *
 * The votes table is the source the aggregate tally is recomputed from — modeled
 * on chatom_reactions: a hard FK to the instance row + cascade, an actor key, and a
 * unique (poll_instance_id, user_id, option_id) so a voter holds at most one row per
 * option (multiselect) and single-select is enforced in the handler.
 */
final class PollTables
{
    /**
     * Create the per-ballot votes table for this space.
     */
    public function createVotesTable(Space $space): void
    {
        Schema::create(PollVote::TABLE, function (Blueprint $table) use ($space): void {
            $this->defineVotes(table: $table, space: $space);
        });
    }

    /**
     * Drop the votes table — the down() counterpart of createVotesTable().
     */
    public function dropVotesTable(): void
    {
        Schema::dropIfExists(PollVote::TABLE);
    }

    /**
     * Columns of chatom_poll_votes:
     *   - key()                            per-space id strategy primary key
     *   - poll_instance_id (reference, FK) the instance row this ballot belongs to,
     *                                      cascadeOnDelete — ballots die with the poll
     *   - user_id (actor)                  the voter (Actor key)
     *   - option_id (string, index)        the chosen PollData option id (the tally key)
     *   - created_at                       when the ballot was cast (no updated_at —
     *                                      a ballot is immutable, toggled by delete/insert)
     *   - unique(poll_instance_id, user_id, option_id)  one row per option per voter:
     *                                      allows several rows per voter on a multiselect
     *                                      poll; single-select is enforced in PollHandler
     *   - index(poll_instance_id, option_id)  the GROUP BY option_id tally recompute
     */
    public function defineVotes(Blueprint $table, Space $space): void
    {
        $ids = $this->ids(space: $space);

        $ids->key(table: $table);
        $ids->reference(table: $table, column: 'poll_instance_id');
        $ids->actor(table: $table, column: 'user_id');

        $table->string('option_id')->index();
        $table->timestamp('created_at')->nullable();

        $table->unique(['poll_instance_id', 'user_id', 'option_id']);
        $table->index(['poll_instance_id', 'option_id']);

        $table->foreign('poll_instance_id')
            ->references('id')
            ->on(PollExtension::TABLE)
            ->cascadeOnDelete();
    }

    private function ids(Space $space): IdStrategy
    {
        return app(IdStrategyResolver::class)->resolve($space->idStrategyKey());
    }
}
