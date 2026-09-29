<?php

declare(strict_types=1);

use Chatom\Forum\Internal\Schema\ForumModerationTables;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Illuminate\Database\Migrations\Migration;

/**
 * The forum post-moderation tables — chatom_forum_flags (a community report on a post,
 * once per user) and chatom_forum_moderation (the append-only audit of moderator
 * hide/restore/resolve actions). Their column shape lives in the package's
 * ForumModerationTables helper (parameterised by the space's IdStrategy so
 * message_id / member_id / actor_id match the messages / actor key type), keeping this
 * migration a one-liner.
 *
 * SCOPE: post-hoc moderation only. The pre-publish PIPELINE and the trust-band table
 * (forum_member_trust) are a DEFERRED 7b follow-up — not created here.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new ForumModerationTables)->createModerationTables(space: $this->space());
    }

    public function down(): void
    {
        (new ForumModerationTables)->dropModerationTables(space: $this->space());
    }

    private function space(): Space
    {
        return app(SpaceRegistry::class)->get((string) config('chatom-forum.space', 'forum'));
    }
};
