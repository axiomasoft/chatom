<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Schema;

use Chatom\Forum\Taxonomy\Internal\Models\ForumCategory;
use Chatom\Forum\Taxonomy\Internal\Models\ForumCategoryTagRule;
use Chatom\Forum\Taxonomy\Internal\Models\ForumTag;
use Chatom\Forum\Taxonomy\Internal\Models\ForumTagGroup;
use Chatom\Forum\Taxonomy\Internal\Models\ForumTagGroupMember;
use Chatom\Forum\Taxonomy\Internal\Models\ForumTopicTag;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Schema\Contracts\IdStrategy;
use Chatom\Schema\IdStrategyResolver;
use Chatom\Spaces\Panel;
use Illuminate\Database\Schema\Blueprint;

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
        ForumSchemaConnection::schema()->create(ForumTopic::TABLE, function (Blueprint $table) use ($panel): void {
            $this->defineTopics(table: $table, panel: $panel);
        });
    }

    public function dropTopicsTable(): void
    {
        ForumSchemaConnection::schema()->dropIfExists(ForumTopic::TABLE);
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

        // Feed ranking scores: NON-NULL default 0 so an unranked topic has a real,
        // cursor-addressable key and sorts deterministically at the tail (a NULL key
        // paginates unstably on PG/MySQL). The reranker is their only writer.
        $table->double('hot_score')->default(0);
        $table->double('top_score')->default(0);
        $table->boolean('needs_rerank')->default(false);
        $table->timestamp('score_updated_at')->nullable();

        $table->json('seo_meta')->nullable();
        $table->timestamps();

        $table->primary('channel_id');

        // Feed order indexes over the real cursor keys — (score, channel_id) matches
        // the (score DESC, channel_id DESC) ORDER BY — plus the reranker's dirty scan.
        $table->index(['hot_score', 'channel_id'], 'chatom_forum_topics_hot_idx');
        $table->index(['top_score', 'channel_id'], 'chatom_forum_topics_top_idx');
        $table->index('needs_rerank', 'chatom_forum_topics_needs_rerank_idx');

        // FK to the FORUM panel's channels table (forum_channels), resolved from the
        // panel — never the default-panel Config::table('channels') (chatom_channels).
        // The shared key type matches because the panel's IdStrategy drives both.
        $table->foreign('channel_id')
            ->references('id')
            ->on($panel->table('channels'))
            ->cascadeOnDelete();
    }

    /**
     * Create the whole taxonomy table set for this panel, in FK-dependency order:
     * categories and tags first (referenced), then groups, group members, the
     * applied-tags pivot and the category↔tag-group rules. Finally wire
     * forum_topics.category_id to forum_categories (the column already exists from
     * the topics migration; here it gains its cascade-null FK).
     */
    public function createTaxonomyTables(Panel $panel): void
    {
        $this->createCategoriesTable(panel: $panel);
        $this->createTagsTable(panel: $panel);
        $this->createTagGroupsTable(panel: $panel);
        $this->createTagGroupMembersTable(panel: $panel);
        $this->createTopicTagsTable(panel: $panel);
        $this->createCategoryTagRulesTable(panel: $panel);
        $this->wireTopicCategoryForeignKey(panel: $panel);
    }

    /**
     * Drop the taxonomy tables in reverse dependency order. The topics FK is dropped
     * first so the categories table can go.
     */
    public function dropTaxonomyTables(): void
    {
        $this->dropTopicCategoryForeignKey();
        ForumSchemaConnection::schema()->dropIfExists(ForumCategoryTagRule::TABLE);
        ForumSchemaConnection::schema()->dropIfExists(ForumTopicTag::TABLE);
        ForumSchemaConnection::schema()->dropIfExists(ForumTagGroupMember::TABLE);
        ForumSchemaConnection::schema()->dropIfExists(ForumTagGroup::TABLE);
        ForumSchemaConnection::schema()->dropIfExists(ForumTag::TABLE);
        ForumSchemaConnection::schema()->dropIfExists(ForumCategory::TABLE);
    }

    public function createCategoriesTable(Panel $panel): void
    {
        $deferSelfReference = $this->needsDeferredSelfReference();

        ForumSchemaConnection::schema()->create(ForumCategory::TABLE, function (Blueprint $table) use ($panel, $deferSelfReference): void {
            $ids = $this->ids(panel: $panel);

            $ids->key(table: $table);
            $ids->reference(table: $table, column: 'parent_id', nullable: true);

            $table->string('slug')->unique();
            $table->string('title');
            $table->integer('position')->default(0);
            $table->json('config')->nullable();
            $table->timestamps();

            if (! $deferSelfReference) {
                $table->foreign('parent_id')
                    ->references('id')
                    ->on(ForumCategory::TABLE)
                    ->nullOnDelete();
            }
        });

        if ($deferSelfReference) {
            ForumSchemaConnection::schema()->table(ForumCategory::TABLE, function (Blueprint $table): void {
                $table->foreign('parent_id')
                    ->references('id')
                    ->on(ForumCategory::TABLE)
                    ->nullOnDelete();
            });
        }
    }

    public function createTagsTable(Panel $panel): void
    {
        $deferSelfReference = $this->needsDeferredSelfReference();

        ForumSchemaConnection::schema()->create(ForumTag::TABLE, function (Blueprint $table) use ($panel, $deferSelfReference): void {
            $ids = $this->ids(panel: $panel);

            $ids->key(table: $table);
            $ids->reference(table: $table, column: 'parent_id', nullable: true);

            $table->string('slug')->unique();
            $table->string('title');
            $table->string('type')->default('facet');
            $table->boolean('is_restricted')->default(false);
            $table->timestamps();

            if (! $deferSelfReference) {
                $table->foreign('parent_id')
                    ->references('id')
                    ->on(ForumTag::TABLE)
                    ->nullOnDelete();
            }
        });

        if ($deferSelfReference) {
            ForumSchemaConnection::schema()->table(ForumTag::TABLE, function (Blueprint $table): void {
                $table->foreign('parent_id')
                    ->references('id')
                    ->on(ForumTag::TABLE)
                    ->nullOnDelete();
            });
        }
    }

    /**
     * On Postgres, `compileCreate` never inlines the primary key into the CREATE
     * TABLE statement — it's added by a separate ALTER TABLE ADD CONSTRAINT that
     * Blueprint queues from the column's fluent `->primary()` flag only after the
     * closure runs, i.e. AFTER an explicit `$table->foreign()` call made inside
     * that same closure. A self-referencing FK (parent_id -> this table's own id)
     * would then run before the primary key exists and fail with "no unique
     * constraint matching given keys". MySQL and SQLite both inline the primary
     * key directly into CREATE TABLE, so they never hit this ordering hazard.
     */
    private function needsDeferredSelfReference(): bool
    {
        return ForumSchemaConnection::schema()->getConnection()->getDriverName() === 'pgsql';
    }

    public function createTagGroupsTable(Panel $panel): void
    {
        ForumSchemaConnection::schema()->create(ForumTagGroup::TABLE, function (Blueprint $table) use ($panel): void {
            $ids = $this->ids(panel: $panel);

            $ids->key(table: $table);
            $table->string('name');
            $ids->reference(table: $table, column: 'parent_tag_id', nullable: true);
            $table->timestamps();

            $table->foreign('parent_tag_id')
                ->references('id')
                ->on(ForumTag::TABLE)
                ->nullOnDelete();
        });
    }

    public function createTagGroupMembersTable(Panel $panel): void
    {
        ForumSchemaConnection::schema()->create(ForumTagGroupMember::TABLE, function (Blueprint $table) use ($panel): void {
            $ids = $this->ids(panel: $panel);

            $ids->reference(table: $table, column: 'tag_group_id');
            $ids->reference(table: $table, column: 'tag_id');

            $table->primary(['tag_group_id', 'tag_id']);

            $table->foreign('tag_group_id')
                ->references('id')
                ->on(ForumTagGroup::TABLE)
                ->cascadeOnDelete();

            $table->foreign('tag_id')
                ->references('id')
                ->on(ForumTag::TABLE)
                ->cascadeOnDelete();
        });
    }

    public function createTopicTagsTable(Panel $panel): void
    {
        ForumSchemaConnection::schema()->create(ForumTopicTag::TABLE, function (Blueprint $table) use ($panel): void {
            $ids = $this->ids(panel: $panel);

            $ids->reference(table: $table, column: 'channel_id');
            $ids->reference(table: $table, column: 'tag_id');

            $table->primary(['channel_id', 'tag_id']);

            $table->foreign('channel_id')
                ->references('channel_id')
                ->on(ForumTopic::TABLE)
                ->cascadeOnDelete();

            $table->foreign('tag_id')
                ->references('id')
                ->on(ForumTag::TABLE)
                ->cascadeOnDelete();
        });
    }

    public function createCategoryTagRulesTable(Panel $panel): void
    {
        ForumSchemaConnection::schema()->create(ForumCategoryTagRule::TABLE, function (Blueprint $table) use ($panel): void {
            $ids = $this->ids(panel: $panel);

            $ids->key(table: $table);
            $ids->reference(table: $table, column: 'category_id');
            $ids->reference(table: $table, column: 'tag_group_id');

            $table->boolean('required')->default(false);
            $table->integer('min_count')->nullable();
            $table->integer('max_count')->nullable();
            $table->boolean('exclusive')->default(false);
            $table->integer('display_order')->default(0);
            $table->timestamps();

            $table->foreign('category_id')
                ->references('id')
                ->on(ForumCategory::TABLE)
                ->cascadeOnDelete();

            $table->foreign('tag_group_id')
                ->references('id')
                ->on(ForumTagGroup::TABLE)
                ->cascadeOnDelete();
        });
    }

    /**
     * Add the cascade-null FK from forum_topics.category_id to forum_categories.id.
     * The column was created by the topics migration without a constraint (the
     * categories table did not exist yet); this binds it now the table is present.
     */
    public function wireTopicCategoryForeignKey(Panel $panel): void
    {
        // SQLite cannot add a FK to an existing table out of band (no ALTER TABLE
        // ADD CONSTRAINT). The relation is enforced at the application layer there;
        // on a real RDBMS (Postgres/MySQL) the constraint is added for real.
        if (ForumSchemaConnection::schema()->getConnection()->getDriverName() === 'sqlite') {
            return;
        }

        ForumSchemaConnection::schema()->table(ForumTopic::TABLE, function (Blueprint $table): void {
            $table->foreign('category_id', 'chatom_forum_topics_category_id_foreign')
                ->references('id')
                ->on(ForumCategory::TABLE)
                ->nullOnDelete();
        });
    }

    /**
     * Drop the forum_topics.category_id FK so the categories table can be dropped.
     * Guarded for SQLite, which cannot drop a named FK out of band.
     */
    public function dropTopicCategoryForeignKey(): void
    {
        if (ForumSchemaConnection::schema()->getConnection()->getDriverName() === 'sqlite') {
            return;
        }

        ForumSchemaConnection::schema()->table(ForumTopic::TABLE, function (Blueprint $table): void {
            $table->dropForeign('chatom_forum_topics_category_id_foreign');
        });
    }

    private function ids(Panel $panel): IdStrategy
    {
        return app(IdStrategyResolver::class)->resolve($panel->idStrategyKey());
    }
}
