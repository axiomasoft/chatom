<?php

declare(strict_types=1);

use Chatom\Forum\Internal\Schema\ForumTables;
use Chatom\Spaces\Panel;
use Chatom\Spaces\PanelRegistry;
use Illuminate\Database\Migrations\Migration;

/**
 * The forum topic sidecar table (chatom_forum_topics) — the 1:1 forum facet of a
 * forum_topic channel. Its column shape lives in the package's ForumTables helper
 * (parameterised by the panel's IdStrategy so channel_id matches the channels key
 * type), keeping this migration a one-liner.
 *
 * channel_id is the shared PK/FK to the forum panel's channels table (forum_channels)
 * with cascadeOnDelete, so deleting a channel takes its topic row with it. The panel
 * is resolved from config('chatom-forum.panel') via the registry (the SINGLE source) — no
 * hardcoded 'default' — so the sidecar binds to the forum panel's own schema.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new ForumTables)->createTopicsTable(panel: $this->panel());
    }

    public function down(): void
    {
        (new ForumTables)->dropTopicsTable();
    }

    private function panel(): Panel
    {
        return app(PanelRegistry::class)->get((string) config('chatom-forum.panel', 'forum'));
    }
};
