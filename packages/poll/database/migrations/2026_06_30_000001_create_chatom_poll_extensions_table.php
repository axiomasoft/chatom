<?php

declare(strict_types=1);

use Chatom\Poll\Models\Internal\PollExtension;
use Chatom\Schema\Internal\SpaceTablesBuilder;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Space;
use Illuminate\Database\Migrations\Migration;

/**
 * The poll INSTANCE child table (chatom_poll_extensions) — the typed stateful child
 * row keyed by the document node's instance_id, holding the denormalized aggregate
 * { tallies, totalVotes } in `data`. Thin and git-visible by design: the column
 * shape is delegated to core's SpaceTablesBuilder::createExtensionTable
 * (instance_id, message_id FK + cascade, version, data jsonb, the cold
 * source_type/source_id pointer, the (space, message_id, instance_id) idempotency
 * unique), so it never drifts from the shared stateful-extension schema.
 *
 * The per-ballot votes table is a separate migration; this is the aggregate row the
 * read surface merges onto the document node and the handler recomputes on a vote.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new SpaceTablesBuilder)->createExtensionTable(
            space: $this->space(),
            tableName: PollExtension::TABLE,
        );
    }

    public function down(): void
    {
        (new SpaceTablesBuilder)->dropExtensionTable(PollExtension::TABLE);
    }

    /**
     * The space this child table belongs to. A single-space package pins the
     * default space; a multi-space deployment resolves the space from the registry.
     */
    private function space(): Space
    {
        return app(SpaceDefinitions::class)->default();
    }
};
