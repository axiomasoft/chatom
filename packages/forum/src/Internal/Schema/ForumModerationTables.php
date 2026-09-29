<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Schema;

use Chatom\Forum\Moderation\Internal\Models\ForumFlag;
use Chatom\Forum\Moderation\Internal\Models\ForumModerationAction;
use Chatom\Schema\Contracts\IdStrategy;
use Chatom\Schema\IdStrategyResolver;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;
use Illuminate\Database\Schema\Blueprint;

/**
 * The single source of truth for the forum post-moderation tables — the community
 * flags (`chatom_forum_flags`) and the append-only moderator audit
 * (`chatom_forum_moderation`). Mirrors core's SpaceTablesBuilder, poll's PollTables
 * and the forum's ForumVoteTables / ForumReadStateTables: the migration stays a
 * one-liner and the column shape lives here, parameterised by the space's IdStrategy
 * so message_id / member_id / actor_id match the messages / actor key type
 * (uuid7 | ulid | bigint).
 *
 * SCOPE: these tables back POST-HOC moderation (a community flag on a live post, a
 * moderator hide/restore, and the flag queue). The pre-publish PIPELINE (rate/content
 * limits, approval-first-N-posts, spam classifier) and the trust-band table
 * (forum_member_trust) are a DEFERRED 7b follow-up — NOT created here.
 */
final class ForumModerationTables
{
    public function createModerationTables(Space $space): void
    {
        $this->createFlagsTable(space: $space);
        $this->createModerationTable(space: $space);
    }

    public function dropModerationTables(Space $space): void
    {
        $schema = app(SpaceTransactions::class)->schema(SpaceId::from(($space)->getId()));
        $schema->dropIfExists(ForumModerationAction::TABLE);
        $schema->dropIfExists(ForumFlag::TABLE);
    }

    /**
     * Columns of chatom_forum_flags — a community report on a post:
     *   - id          (key)      space IdStrategy surrogate key (uuid7 | ulid | bigint)
     *   - message_id  (reference) the flagged post (Message key type)
     *   - flagger_member_id (actor) the member who reported it (Actor key type)
     *   - reason      (string)   the free-text report reason
     *   - resolved_at (timestamp, nullable) null while OPEN; stamped when a moderator
     *                            clears it (directly or implicitly on hide)
     *   - resolved_by_member_id (actor, nullable) who resolved it
     *   - timestamps
     *   - unique (message_id, flagger_member_id) ONE flag per (post, reporter): the
     *                            once-per-user rule as a DB constraint, the key the
     *                            idempotent upsert targets
     *   - index (message_id, resolved_at) the open-flag sweep on hide and the per-post
     *                            queue read
     *
     * FK on message_id is added on a real RDBMS; SQLite cannot reference the
     * space-bound messages table out of band, so the relation is app-enforced there.
     */
    public function defineFlags(Blueprint $table, Space $space): void
    {
        $ids = $this->ids(space: $space);

        $ids->key(table: $table);
        $ids->reference(table: $table, column: 'message_id');
        $ids->actor(table: $table, column: 'flagger_member_id');

        $table->string('reason');
        $table->timestamp('resolved_at')->nullable();
        $ids->actor(table: $table, column: 'resolved_by_member_id', nullable: true);
        $table->timestamps();

        $table->unique(['message_id', 'flagger_member_id'], 'chatom_forum_flags_message_flagger_unique');
        $table->index(['message_id', 'resolved_at'], 'chatom_forum_flags_message_resolved_idx');

        if (app(SpaceTransactions::class)->connection(SpaceId::from(($space)->getId()))->getDriverName() !== 'sqlite') {
            $table->foreign('message_id')
                ->references('id')
                ->on($space->table('messages'))
                ->cascadeOnDelete();
        }
    }

    /**
     * Columns of chatom_forum_moderation — the append-only moderator audit:
     *   - id          (key)      space IdStrategy surrogate key
     *   - message_id  (reference) the moderated post
     *   - action      (string)   hide | restore | resolve_flag
     *   - reason_code (string, nullable) an optional coded reason
     *   - note        (string, nullable) an optional free-text moderator note
     *   - actor_id    (actor)    the moderator who acted
     *   - prev_status (string, nullable) the message status BEFORE the action
     *   - new_status  (string, nullable) the message status AFTER the action
     *   - created_at only (append-only — the row never updates)
     *   - index (message_id, created_at) the per-post audit trail read
     *
     * FK on message_id is added on a real RDBMS; SQLite cannot reference the
     * space-bound messages table out of band, so the relation is app-enforced there.
     */
    public function defineModeration(Blueprint $table, Space $space): void
    {
        $ids = $this->ids(space: $space);

        $ids->key(table: $table);
        $ids->reference(table: $table, column: 'message_id');

        $table->string('action');
        $table->string('reason_code')->nullable();
        $table->text('note')->nullable();
        $ids->actor(table: $table, column: 'actor_id');
        $table->string('prev_status')->nullable();
        $table->string('new_status')->nullable();
        $table->timestamp('created_at')->nullable();

        $table->index(['message_id', 'created_at'], 'chatom_forum_moderation_message_created_idx');

        if (app(SpaceTransactions::class)->connection(SpaceId::from(($space)->getId()))->getDriverName() !== 'sqlite') {
            $table->foreign('message_id')
                ->references('id')
                ->on($space->table('messages'))
                ->cascadeOnDelete();
        }
    }

    private function createFlagsTable(Space $space): void
    {
        app(SpaceTransactions::class)->schema(SpaceId::from(($space)->getId()))->create(ForumFlag::TABLE, function (Blueprint $table) use ($space): void {
            $this->defineFlags(table: $table, space: $space);
        });
    }

    private function createModerationTable(Space $space): void
    {
        app(SpaceTransactions::class)->schema(SpaceId::from(($space)->getId()))->create(ForumModerationAction::TABLE, function (Blueprint $table) use ($space): void {
            $this->defineModeration(table: $table, space: $space);
        });
    }

    private function ids(Space $space): IdStrategy
    {
        return app(IdStrategyResolver::class)->resolve($space->idStrategyKey());
    }
}
