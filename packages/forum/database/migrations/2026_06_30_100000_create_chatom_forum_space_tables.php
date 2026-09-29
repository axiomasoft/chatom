<?php

declare(strict_types=1);

use Chatom\Schema\Internal\SpaceTablesBuilder;
use Chatom\Spaces\Internal\SpaceRegistry;
use Illuminate\Database\Migrations\Migration;

/**
 * The forum space's per-space conversational tables (forum_channels,
 * forum_members, forum_messages + the per-space core forum_reactions,
 * forum_mentions, forum_attachments). The forum runs on its OWN chatom space
 * (D12), so this isolates its channels/posts/members from the default-space
 * chatom_* schema.
 *
 * Thin and git-visible by design (mirroring chatom:make-space output): the space
 * is resolved from the registry at migration time and the column definitions are
 * delegated to SpaceTablesBuilder, so this file never drifts from the shared
 * schema. Timestamped EARLIER than the forum side-table migrations (100001+) so
 * the chatom_forum_topics FK to forum_channels resolves once P2 re-points it.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new SpaceTablesBuilder)->createAll(
            app(SpaceRegistry::class)->get((string) config('chatom-forum.space', 'forum')),
        );
    }

    public function down(): void
    {
        (new SpaceTablesBuilder)->dropAll(
            app(SpaceRegistry::class)->get((string) config('chatom-forum.space', 'forum')),
        );
    }
};
