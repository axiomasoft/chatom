<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Schema;

use Chatom\Forum\Moderation\Internal\Models\ForumMemberTrust;
use Chatom\Schema\Contracts\IdStrategy;
use Chatom\Schema\IdStrategyResolver;
use Chatom\Spaces\Space;
use Illuminate\Database\Schema\Blueprint;

/**
 * The single source of truth for the forum trust-band table
 * (`chatom_forum_member_trust`). Mirrors core's SpaceTablesBuilder, poll's PollTables
 * and the forum's ForumModerationTables / ForumReadStateTables: the migration stays a
 * one-liner and the column shape lives here, parameterised by the space's IdStrategy so
 * member_id matches the actor key type (uuid7 | ulid | bigint).
 *
 * SCOPE (slice 7b): a THIN, STORED band — a per-member trust LEVEL that
 * narrows/expands the RBAC grant, read by the pre-publish pipeline gates. The
 * engagement counters (posts_read / replies / likes_received) are recorded for a
 * FUTURE auto-promotion sweep but are NOT read by anything in 7b — auto-promotion is
 * DEFERRED, so the level is administered, not earned automatically. last_recalc_at is
 * likewise reserved for that deferred sweep.
 */
final class ForumTrustTables
{
    public function createTrustTables(Space $space): void
    {
        ForumSchemaConnection::schema()->create(ForumMemberTrust::TABLE, function (Blueprint $table) use ($space): void {
            $this->defineMemberTrust(table: $table, space: $space);
        });
    }

    public function dropTrustTables(): void
    {
        ForumSchemaConnection::schema()->dropIfExists(ForumMemberTrust::TABLE);
    }

    /**
     * Columns of chatom_forum_member_trust — one row per member's stored trust band:
     *   - member_id (actor, PRIMARY) the member this band belongs to; one row per member
     *   - level         (smallInteger default 0) the STORED trust level the pipeline
     *                   gates compare a member against. Higher = more trusted. A member
     *                   with NO row inherits config('chatom-forum.moderation.default_trust_level').
     *   - posts_read    (unsignedInteger default 0) engagement counter — recorded for the
     *                   DEFERRED auto-promotion sweep, unread by 7b.
     *   - replies       (unsignedInteger default 0) engagement counter — DEFERRED sweep.
     *   - likes_received (unsignedInteger default 0) engagement counter — DEFERRED sweep.
     *   - last_recalc_at (timestamp, nullable) when the DEFERRED sweep last recomputed
     *                   this row; null until auto-promotion ships.
     *   - timestamps
     */
    public function defineMemberTrust(Blueprint $table, Space $space): void
    {
        $ids = $this->ids(space: $space);

        $ids->actor(table: $table, column: 'member_id');

        $table->smallInteger('level')->default(0);
        $table->unsignedInteger('posts_read')->default(0);
        $table->unsignedInteger('replies')->default(0);
        $table->unsignedInteger('likes_received')->default(0);
        $table->timestamp('last_recalc_at')->nullable();
        $table->timestamps();

        $table->primary('member_id');
    }

    private function ids(Space $space): IdStrategy
    {
        return app(IdStrategyResolver::class)->resolve($space->idStrategyKey());
    }
}
