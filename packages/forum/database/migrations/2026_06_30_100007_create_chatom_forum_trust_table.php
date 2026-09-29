<?php

declare(strict_types=1);

use Chatom\Forum\Internal\Schema\ForumTrustTables;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Illuminate\Database\Migrations\Migration;

/**
 * The forum trust-band table — chatom_forum_member_trust (one row per member's STORED
 * trust level, the thin band the pre-publish pipeline gates read). Its column shape
 * lives in the package's ForumTrustTables helper (parameterised by the space's
 * IdStrategy so member_id matches the actor key type), keeping this migration a
 * one-liner.
 *
 * The band is a STORED / administered level, NOT engagement-driven auto-promotion:
 * the counter columns and last_recalc_at are reserved for a DEFERRED sweep and unread
 * by slice 7b. A member with no row inherits config('chatom-forum.moderation.default_trust_level'),
 * so this table changes NOTHING about existing behaviour until a host lowers thresholds.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new ForumTrustTables)->createTrustTables(space: $this->space());
    }

    public function down(): void
    {
        (new ForumTrustTables)->dropTrustTables();
    }

    private function space(): Space
    {
        return app(SpaceRegistry::class)->get((string) config('chatom-forum.space', 'forum'));
    }
};
