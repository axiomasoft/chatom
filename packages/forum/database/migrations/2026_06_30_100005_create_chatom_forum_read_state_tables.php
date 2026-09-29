<?php

declare(strict_types=1);

use Chatom\Forum\Internal\Schema\ForumReadStateTables;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Illuminate\Database\Migrations\Migration;

/**
 * The forum read-tracking + subscription tables — chatom_forum_topic_user_state (the
 * per-viewer forward-only read watermark on a topic) and chatom_forum_subscriptions
 * (explicit watch subscriptions for topic|category|tag targets with a level). Their
 * column shape lives in the package's ForumReadStateTables helper (parameterised by
 * the space's IdStrategy so member_id / channel_id / target_id match the actor /
 * channels key type), keeping this migration a one-liner.
 *
 * Read-tracking here is DISTINCT from chat's core last_read pointer: a forum uses a
 * forward-only high-watermark (last_seen_post_number) driving unread/new-since, not a
 * single message cursor.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new ForumReadStateTables)->createReadStateTables(space: $this->space());
    }

    public function down(): void
    {
        (new ForumReadStateTables)->dropReadStateTables();
    }

    private function space(): Space
    {
        return app(SpaceRegistry::class)->get((string) config('chatom-forum.space', 'forum'));
    }
};
