<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Schema;

use Chatom\Forum\ReadState\Internal\Models\ForumTopicUserState;
use Chatom\Forum\Subscriptions\Internal\Models\ForumSubscription;
use Chatom\Schema\Contracts\IdStrategy;
use Chatom\Schema\IdStrategyResolver;
use Chatom\Spaces\Panel;
use Illuminate\Database\Schema\Blueprint;

/**
 * The single source of truth for the forum read-tracking + subscription tables — the
 * per-viewer topic watermark (`chatom_forum_topic_user_state`) and the explicit watch
 * subscriptions (`chatom_forum_subscriptions`). Mirrors core's PanelTablesBuilder,
 * poll's PollTables and the forum's ForumTables / ForumVoteTables: the migration stays
 * a one-liner and the column shape lives here, parameterised by the panel's IdStrategy
 * so member_id / channel_id / target_id match the actor / channels key type
 * (uuid7 | ulid | bigint).
 *
 * Forum read-tracking is DISTINCT from chat's core last_read pointer (the per-member
 * last_read_at on channel_members): a forum uses a forward-only HIGH-WATERMARK
 * (last_seen_post_number) so "unread / new-since" derives from the topic's latest post
 * ordinal, not a single message cursor. It is a package side table keyed to the FORUM
 * panel, never a core column.
 */
final class ForumReadStateTables
{
    public function createReadStateTables(Panel $panel): void
    {
        $this->createTopicUserStateTable(panel: $panel);
        $this->createSubscriptionsTable(panel: $panel);
    }

    public function dropReadStateTables(): void
    {
        ForumSchemaConnection::schema()->dropIfExists(ForumSubscription::TABLE);
        ForumSchemaConnection::schema()->dropIfExists(ForumTopicUserState::TABLE);
    }

    /**
     * Columns of chatom_forum_topic_user_state — the per-viewer, per-topic read
     * watermark:
     *   - member_id (actor)     the viewer whose read state this is
     *   - channel_id (reference) the topic channel the watermark points into
     *   - last_seen_post_number (unsignedInteger default 0) the FORWARD-ONLY
     *                            high-watermark: the highest post ordinal the viewer
     *                            has read. Never moved backwards — the read Action
     *                            keeps the max.
     *   - last_read_at          when the watermark was last advanced (stamped now)
     *   - notification_level    per-topic override ('normal' default), reserved for the
     *                            later notification-delivery slice
     *   - timestamps
     *   - primary (member_id, channel_id) one row per (viewer, topic): the unique key
     *                            the race-safe forward-only upsert targets, and the
     *                            batched read-path lookup (member_id=? AND channel_id IN)
     *
     * FK on channel_id is added on a real RDBMS; SQLite cannot reference the
     * panel-bound channels table out of band, so the relation is app-enforced there.
     */
    public function defineTopicUserState(Blueprint $table, Panel $panel): void
    {
        $ids = $this->ids(panel: $panel);

        $ids->actor(table: $table, column: 'member_id');
        $ids->reference(table: $table, column: 'channel_id');

        $table->unsignedInteger('last_seen_post_number')->default(0);
        $table->timestamp('last_read_at')->nullable();
        $table->string('notification_level')->default('normal');
        $table->timestamps();

        $table->primary(['member_id', 'channel_id']);

        // FK to the FORUM panel's channels table (forum_channels), resolved from the
        // panel — never the default-panel Config::table('channels') (chatom_channels).
        if (ForumSchemaConnection::schema()->getConnection()->getDriverName() !== 'sqlite') {
            $table->foreign('channel_id')
                ->references('id')
                ->on($panel->table('channels'))
                ->cascadeOnDelete();
        }
    }

    /**
     * Columns of chatom_forum_subscriptions — an explicit watch subscription:
     *   - id         (key)     panel IdStrategy surrogate key (uuid7 | ulid | bigint)
     *   - member_id  (actor)   the subscriber
     *   - target_type (string) one of topic | category | tag — the kind of thing watched
     *   - target_id  (string)  the watched entity's id (a channel id for topic, a
     *                          forum_categories / forum_tags id otherwise); kept a plain
     *                          string so ONE table covers all three polymorphic targets
     *   - level      (string)  muted | normal | tracking | watching (default 'normal')
     *   - timestamps
     *   - unique (member_id, target_type, target_id) one subscription per (member,
     *                          target): a create/update is an UPSERT on this key
     *   - index (target_type, target_id) the later notification fan-out's watcher scan
     *                          (deferred slice), and the batched muted-topic lookup here
     */
    public function defineSubscriptions(Blueprint $table, Panel $panel): void
    {
        $ids = $this->ids(panel: $panel);

        $ids->key(table: $table);
        $ids->actor(table: $table, column: 'member_id');

        $table->string('target_type');
        $table->string('target_id');
        $table->string('level')->default('normal');
        $table->timestamps();

        $table->unique(['member_id', 'target_type', 'target_id'], 'chatom_forum_subscriptions_member_target_unique');
        $table->index(['target_type', 'target_id'], 'chatom_forum_subscriptions_target_idx');
    }

    private function createTopicUserStateTable(Panel $panel): void
    {
        ForumSchemaConnection::schema()->create(ForumTopicUserState::TABLE, function (Blueprint $table) use ($panel): void {
            $this->defineTopicUserState(table: $table, panel: $panel);
        });
    }

    private function createSubscriptionsTable(Panel $panel): void
    {
        ForumSchemaConnection::schema()->create(ForumSubscription::TABLE, function (Blueprint $table) use ($panel): void {
            $this->defineSubscriptions(table: $table, panel: $panel);
        });
    }

    private function ids(Panel $panel): IdStrategy
    {
        return app(IdStrategyResolver::class)->resolve($panel->idStrategyKey());
    }
}
