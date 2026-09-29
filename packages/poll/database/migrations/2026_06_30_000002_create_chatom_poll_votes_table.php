<?php

declare(strict_types=1);

use Chatom\Poll\Internal\Schema\PollTables;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Space;
use Illuminate\Database\Migrations\Migration;

/**
 * The per-ballot votes table (chatom_poll_votes) — the source of truth the aggregate
 * tally is recomputed from, modeled on chatom_reactions. Its column shape lives in
 * the package's PollTables helper (parameterised by the space's IdStrategy so the
 * keys match the rest of the space schema), keeping this migration a one-liner.
 *
 * Must run AFTER the instance-table migration: poll_instance_id is a hard FK to
 * chatom_poll_extensions.id with cascadeOnDelete, so a deleted poll takes its
 * ballots with it.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new PollTables)->createVotesTable(space: $this->space());
    }

    public function down(): void
    {
        (new PollTables)->dropVotesTable();
    }

    private function space(): Space
    {
        return app(SpaceDefinitions::class)->default();
    }
};
