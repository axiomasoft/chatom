<?php

declare(strict_types=1);

use Chatom\Panels\Panel;
use Chatom\Poll\Models\PollExtension;
use Chatom\Schema\PanelTablesBuilder;
use Illuminate\Database\Migrations\Migration;

/**
 * The poll INSTANCE child table (chatom_poll_extensions) — the typed stateful child
 * row keyed by the document node's instance_id, holding the denormalized aggregate
 * { tallies, totalVotes } in `data`. Thin and git-visible by design: the column
 * shape is delegated to core's PanelTablesBuilder::createExtensionTable
 * (instance_id, message_id FK + cascade, version, data jsonb, the cold
 * source_type/source_id pointer, the (panel, message_id, instance_id) idempotency
 * unique), so it never drifts from the shared stateful-extension schema.
 *
 * The per-ballot votes table is a separate migration; this is the aggregate row the
 * read surface merges onto the document node and the handler recomputes on a vote.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new PanelTablesBuilder)->createExtensionTable(
            panel: $this->panel(),
            tableName: PollExtension::TABLE,
        );
    }

    public function down(): void
    {
        (new PanelTablesBuilder)->dropExtensionTable(PollExtension::TABLE);
    }

    /**
     * The panel this child table belongs to. A single-panel package pins the
     * default panel; a multi-panel deployment resolves the panel from the registry.
     */
    private function panel(): Panel
    {
        return (new Panel)->id('default');
    }
};
