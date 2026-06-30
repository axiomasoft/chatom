<?php

declare(strict_types=1);

namespace Chatom\Forum\Schema;

use Chatom\Contracts\IdStrategy;
use Chatom\Forum\Models\ForumTopic;
use Chatom\Panels\Panel;
use Chatom\Schema\IdStrategyResolver;
use Chatom\Support\Config;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The single source of truth for the forum package's OWN table, the 1:1 topic
 * sidecar `chatom_forum_topics`. Mirrors core's PanelTablesBuilder and poll's
 * PollTables: the migration stays a one-liner and the column shape lives here,
 * parameterised by the panel's IdStrategy so channel_id matches the channels key
 * type (uuid7 | ulid | bigint).
 *
 * channel_id is the PRIMARY key AND a cascade FK to channels.id — a topic is the
 * forum facet of exactly one channel and is destroyed with it (no orphan rows,
 * no separate surrogate key to keep in sync).
 */
final class ForumTables
{
    public function createTopicsTable(Panel $panel): void
    {
        Schema::create(ForumTopic::TABLE, function (Blueprint $table) use ($panel): void {
            $this->defineTopics(table: $table, panel: $panel);
        });
    }

    public function dropTopicsTable(): void
    {
        Schema::dropIfExists(ForumTopic::TABLE);
    }

    /**
     * Columns of chatom_forum_topics. channel_id is the shared PK/FK; the rest is
     * the forum overlay (slug, pointers, ranking, moderation timestamps).
     */
    public function defineTopics(Blueprint $table, Panel $panel): void
    {
        $ids = $this->ids(panel: $panel);

        // channel_id: same key type as channels, set primary below.
        $ids->reference(table: $table, column: 'channel_id');

        $table->string('slug')->unique();

        $ids->reference(table: $table, column: 'first_message_id', nullable: true);
        $ids->reference(table: $table, column: 'accepted_message_id', nullable: true);
        $table->timestamp('accepted_at')->nullable();
        $ids->actor(table: $table, column: 'accepted_by_member_id', nullable: true);

        $table->string('forum_mode')->default('flat');
        $table->string('sort_mode')->nullable();
        $table->integer('view_count')->default(0);

        $table->timestamp('pinned_at')->nullable();
        $table->timestamp('closed_at')->nullable();
        $ids->reference(table: $table, column: 'category_id', nullable: true);

        $table->double('hot_score')->nullable();
        $table->double('top_score')->nullable();
        $table->boolean('needs_rerank')->default(false);
        $table->timestamp('score_updated_at')->nullable();

        $table->json('seo_meta')->nullable();
        $table->timestamps();

        $table->primary('channel_id');

        $table->foreign('channel_id')
            ->references('id')
            ->on(Config::table('channels'))
            ->cascadeOnDelete();
    }

    private function ids(Panel $panel): IdStrategy
    {
        return app(IdStrategyResolver::class)->resolve($panel->idStrategyKey());
    }
}
