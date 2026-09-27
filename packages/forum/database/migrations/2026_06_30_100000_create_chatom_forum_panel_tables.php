<?php

declare(strict_types=1);

use Chatom\Panels\PanelRegistry;
use Chatom\Schema\PanelTablesBuilder;
use Illuminate\Database\Migrations\Migration;

/**
 * The forum panel's per-panel conversational tables (forum_channels,
 * forum_members, forum_messages + the per-panel core forum_reactions,
 * forum_mentions, forum_attachments). The forum runs on its OWN chatom panel
 * (D12), so this isolates its channels/posts/members from the default-panel
 * chatom_* schema.
 *
 * Thin and git-visible by design (mirroring chatom:make-panel output): the panel
 * is resolved from the registry at migration time and the column definitions are
 * delegated to PanelTablesBuilder, so this file never drifts from the shared
 * schema. Timestamped EARLIER than the forum side-table migrations (100001+) so
 * the chatom_forum_topics FK to forum_channels resolves once P2 re-points it.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new PanelTablesBuilder)->createAll(
            app(PanelRegistry::class)->get((string) config('chatom-forum.panel', 'forum')),
        );
    }

    public function down(): void
    {
        (new PanelTablesBuilder)->dropAll(
            app(PanelRegistry::class)->get((string) config('chatom-forum.panel', 'forum')),
        );
    }
};
