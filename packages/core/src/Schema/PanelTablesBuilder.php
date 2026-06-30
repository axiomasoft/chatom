<?php

declare(strict_types=1);

namespace Chatom\Schema;

use Chatom\Contracts\IdStrategy;
use Chatom\Panels\Panel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * The single source of truth for a chat panel's per-panel table definitions
 * (F9/D2/D12). Every table is parameterised by a Panel: physical names come from
 * the panel table map (or its prefix, or the global default), the key/reference
 * column shape comes from the panel's IdStrategy, and feature flags decide which
 * tables exist at all. The base default-panel migrations delegate here so there
 * is one definition for both the shipped chatom_* schema and any generated
 * per-panel schema — no drift.
 *
 * D2 scope: this builds ONLY the base per-panel tables. Custom domain columns are
 * the consumer's job via their own follow-up migrations. The global webhook and
 * outbox tables are NOT per-panel and are never created here.
 */
final class PanelTablesBuilder
{
    /**
     * Create every table this panel needs, in dependency order, honouring its
     * feature flags. members/reactions/attachments/pins are gated; channels,
     * messages and mentions are always present.
     */
    public function createAll(Panel $panel): void
    {
        $ids = $this->ids(panel: $panel);

        Schema::create($panel->table('channels'), function (Blueprint $table) use ($panel, $ids): void {
            $this->defineChannels(table: $table, panel: $panel, ids: $ids);
        });

        if ($panel->featureEnabled('participants')) {
            Schema::create($panel->table('members'), function (Blueprint $table) use ($panel, $ids): void {
                $this->defineMembers(table: $table, panel: $panel, ids: $ids);
            });
        }

        Schema::create($panel->table('messages'), function (Blueprint $table) use ($panel, $ids): void {
            $this->defineMessages(table: $table, panel: $panel, ids: $ids);
        });

        if ($panel->featureEnabled('reactions')) {
            Schema::create($panel->table('reactions'), function (Blueprint $table) use ($panel, $ids): void {
                $this->defineReactions(table: $table, panel: $panel, ids: $ids);
            });
        }

        if ($panel->featureEnabled('attachments')) {
            Schema::create($panel->table('attachments'), function (Blueprint $table) use ($panel, $ids): void {
                $this->defineAttachments(table: $table, panel: $panel, ids: $ids);
            });
        }

        if ($panel->featureEnabled('pins')) {
            Schema::create($panel->table('pins'), function (Blueprint $table) use ($panel, $ids): void {
                $this->definePins(table: $table, panel: $panel, ids: $ids);
            });
        }

        Schema::create($panel->table('mentions'), function (Blueprint $table) use ($panel, $ids): void {
            $this->defineMentions(table: $table, panel: $panel, ids: $ids);
        });
    }

    /**
     * Drop every table this panel owns, in reverse dependency order. Each drop is
     * guarded so a panel whose feature set changed can still be torn down.
     */
    public function dropAll(Panel $panel): void
    {
        Schema::dropIfExists($panel->table('mentions'));
        Schema::dropIfExists($panel->table('pins'));
        Schema::dropIfExists($panel->table('attachments'));
        Schema::dropIfExists($panel->table('reactions'));
        Schema::dropIfExists($panel->table('messages'));
        Schema::dropIfExists($panel->table('members'));
        Schema::dropIfExists($panel->table('channels'));
    }

    /**
     * Create a single entity's table for this panel. The base default-panel
     * migrations call these one-per-file so each file stays the canonical
     * column source for its own table while sharing these definitions with the
     * generated per-panel schema. Entity is a base key: channels|members|
     * messages|reactions|attachments|pins|mentions.
     */
    public function createTable(Panel $panel, string $entity): void
    {
        $ids = $this->ids(panel: $panel);

        Schema::create($panel->table($entity), function (Blueprint $table) use ($panel, $ids, $entity): void {
            match ($entity) {
                'channels' => $this->defineChannels(table: $table, panel: $panel, ids: $ids),
                'members' => $this->defineMembers(table: $table, panel: $panel, ids: $ids),
                'messages' => $this->defineMessages(table: $table, panel: $panel, ids: $ids),
                'reactions' => $this->defineReactions(table: $table, panel: $panel, ids: $ids),
                'attachments' => $this->defineAttachments(table: $table, panel: $panel, ids: $ids),
                'pins' => $this->definePins(table: $table, panel: $panel, ids: $ids),
                'mentions' => $this->defineMentions(table: $table, panel: $panel, ids: $ids),
                default => throw new InvalidArgumentException("Unknown chatom panel entity [{$entity}]."),
            };
        });
    }

    /**
     * Drop a single entity's table for this panel — the down() counterpart of
     * createTable().
     */
    public function dropTable(Panel $panel, string $entity): void
    {
        Schema::dropIfExists($panel->table($entity));
    }

    private function defineChannels(Blueprint $table, Panel $panel, IdStrategy $ids): void
    {
        $ids->key(table: $table);
        $this->panelDiscriminator(table: $table);

        $table->string('type')->index();
        $table->string('name')->nullable();
        $table->text('description')->nullable();
        $table->string('avatar_url')->nullable();
        $ids->actor(table: $table, column: 'created_by');
        $table->json('settings')->nullable();
        $this->extraData(table: $table, panel: $panel);
        $table->boolean('frozen')->default(false);
        $ids->reference(table: $table, column: 'last_message_id', nullable: true);
        $table->timestamp('last_message_at')->nullable()->index();
        $table->unsignedInteger('member_count')->default(0);
        $table->timestamp('archived_at')->nullable();
        $table->softDeletes();
        $table->timestamps();

        $table->index(['panel', 'type']);
        $table->index(['panel', 'last_message_at']);
    }

    private function defineMembers(Blueprint $table, Panel $panel, IdStrategy $ids): void
    {
        $ids->key(table: $table);
        $ids->reference(table: $table, column: 'channel_id');
        $ids->actor(table: $table, column: 'user_id');

        $table->string('channel_role');
        $table->timestamp('joined_at');
        $table->timestamp('left_at')->nullable();
        $table->timestamp('muted_until')->nullable();
        $ids->reference(table: $table, column: 'last_read_message_id', nullable: true);
        $table->timestamp('last_read_at')->nullable();
        $table->unsignedInteger('unread_count')->default(0);
        $table->boolean('notifications')->default(true);
        $table->timestamps();

        $table->unique(['channel_id', 'user_id']);
        $table->index(['user_id', 'left_at']);

        $table->foreign('channel_id')
            ->references('id')
            ->on($panel->table('channels'))
            ->cascadeOnDelete();
    }

    private function defineMessages(Blueprint $table, Panel $panel, IdStrategy $ids): void
    {
        $ids->key(table: $table);
        $this->panelDiscriminator(table: $table);
        $ids->reference(table: $table, column: 'channel_id');
        $ids->actor(table: $table, column: 'sender_id');

        $table->string('type');
        $table->json('content')->nullable();
        $table->text('body')->nullable();
        $table->string('status');
        $table->boolean('silent')->default(false);
        $ids->reference(table: $table, column: 'reply_to_id', nullable: true);
        $ids->reference(table: $table, column: 'parent_id', nullable: true);
        $ids->reference(table: $table, column: 'thread_root_id', nullable: true);
        $table->unsignedInteger('reply_count')->default(0);
        $ids->reference(table: $table, column: 'quoted_message_id', nullable: true);
        $table->string('client_message_id')->nullable();
        $table->json('reaction_summary')->nullable();
        $this->extraData(table: $table, panel: $panel);
        $table->timestamp('edited_at')->nullable();
        $table->softDeletes();
        $table->timestamps();

        $table->index(['channel_id', 'created_at']);
        $table->unique(['channel_id', 'client_message_id']);

        $table->foreign('channel_id')
            ->references('id')
            ->on($panel->table('channels'))
            ->cascadeOnDelete();
    }

    private function defineReactions(Blueprint $table, Panel $panel, IdStrategy $ids): void
    {
        $ids->key(table: $table);
        $ids->reference(table: $table, column: 'message_id');
        $ids->actor(table: $table, column: 'user_id');

        $table->string('emoji');
        $table->timestamp('created_at')->nullable();

        $table->unique(['message_id', 'user_id', 'emoji']);

        $table->foreign('message_id')
            ->references('id')
            ->on($panel->table('messages'))
            ->cascadeOnDelete();
    }

    private function defineAttachments(Blueprint $table, Panel $panel, IdStrategy $ids): void
    {
        $ids->key(table: $table);
        $ids->reference(table: $table, column: 'message_id');

        $table->string('type');
        $table->string('url');
        $table->unsignedInteger('size_bytes');
        $table->string('name')->nullable();
        $table->json('meta')->nullable();
        $table->timestamps();

        $table->foreign('message_id')
            ->references('id')
            ->on($panel->table('messages'))
            ->cascadeOnDelete();
    }

    private function definePins(Blueprint $table, Panel $panel, IdStrategy $ids): void
    {
        $ids->key(table: $table);
        $ids->reference(table: $table, column: 'channel_id');
        $ids->reference(table: $table, column: 'message_id');
        $ids->actor(table: $table, column: 'pinned_by');

        $table->timestamp('pinned_at');

        $table->unique(['channel_id', 'message_id']);

        $table->foreign('channel_id')
            ->references('id')
            ->on($panel->table('channels'))
            ->cascadeOnDelete();

        $table->foreign('message_id')
            ->references('id')
            ->on($panel->table('messages'))
            ->cascadeOnDelete();
    }

    private function defineMentions(Blueprint $table, Panel $panel, IdStrategy $ids): void
    {
        $ids->key(table: $table);
        $ids->reference(table: $table, column: 'message_id');
        $ids->actor(table: $table, column: 'user_id');

        $table->timestamp('created_at')->nullable();

        $table->unique(['message_id', 'user_id']);

        $table->foreign('message_id')
            ->references('id')
            ->on($panel->table('messages'))
            ->cascadeOnDelete();
    }

    /**
     * The default-panel discriminator column, identical to ChatomSchema::panel().
     */
    private function panelDiscriminator(Blueprint $table): void
    {
        $table->string(column: 'panel')->default(value: 'default')->index();
    }

    /**
     * The optional extra_data jsonb escape hatch, gated per panel (D4). Mirrors
     * ChatomSchema::extraData(): the default panel keeps extra_data enabled.
     */
    private function extraData(Blueprint $table, Panel $panel): void
    {
        if (! $panel->featureEnabled('extra_data')) {
            return;
        }

        $table->json(column: 'extra_data')->nullable();
    }

    private function ids(Panel $panel): IdStrategy
    {
        return app(IdStrategyResolver::class)->resolve($panel->idStrategyKey());
    }
}
