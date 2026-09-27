<?php

declare(strict_types=1);

namespace Chatom\Schema;

use Chatom\Contracts\IdStrategy;
use Chatom\Panels\Panel;
use Chatom\Support\PanelTransaction;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder as SchemaBuilder;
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
     * messages, mentions and receipts are always present.
     */
    public function createAll(Panel $panel): void
    {
        $schema = $this->schema($panel);
        $ids = $this->ids(panel: $panel);

        $schema->create($panel->table('channels'), function (Blueprint $table) use ($panel, $ids): void {
            $this->defineChannels(table: $table, panel: $panel, ids: $ids);
        });

        if ($panel->featureEnabled('participants')) {
            $schema->create($panel->table('members'), function (Blueprint $table) use ($panel, $ids): void {
                $this->defineMembers(table: $table, panel: $panel, ids: $ids);
            });
        }

        $schema->create($panel->table('messages'), function (Blueprint $table) use ($panel, $ids): void {
            $this->defineMessages(table: $table, panel: $panel, ids: $ids);
        });

        if ($panel->featureEnabled('reactions')) {
            $schema->create($panel->table('reactions'), function (Blueprint $table) use ($panel, $ids): void {
                $this->defineReactions(table: $table, panel: $panel, ids: $ids);
            });
        }

        if ($panel->featureEnabled('attachments')) {
            $schema->create($panel->table('attachments'), function (Blueprint $table) use ($panel, $ids): void {
                $this->defineAttachments(table: $table, panel: $panel, ids: $ids);
            });
        }

        if ($panel->featureEnabled('pins')) {
            $schema->create($panel->table('pins'), function (Blueprint $table) use ($panel, $ids): void {
                $this->definePins(table: $table, panel: $panel, ids: $ids);
            });
        }

        $schema->create($panel->table('mentions'), function (Blueprint $table) use ($panel, $ids): void {
            $this->defineMentions(table: $table, panel: $panel, ids: $ids);
        });

        $schema->create($panel->table('receipts'), function (Blueprint $table) use ($panel): void {
            $this->defineReceipts(table: $table, panel: $panel);
        });

        $this->createDeliveryLedger(panel: $panel);
    }

    /**
     * Drop every table this panel owns, in reverse dependency order. Each drop is
     * guarded so a panel whose feature set changed can still be torn down.
     */
    public function dropAll(Panel $panel): void
    {
        $schema = $this->schema($panel);
        $schema->dropIfExists($panel->table('webhook_deliveries'));
        $schema->dropIfExists($panel->table('webhook_endpoints'));
        $schema->dropIfExists($panel->table('outbox'));
        $schema->dropIfExists($panel->table('receipts'));
        $schema->dropIfExists($panel->table('mentions'));
        $schema->dropIfExists($panel->table('pins'));
        $schema->dropIfExists($panel->table('attachments'));
        $schema->dropIfExists($panel->table('reactions'));
        $schema->dropIfExists($panel->table('messages'));
        $schema->dropIfExists($panel->table('members'));
        $schema->dropIfExists($panel->table('channels'));
    }

    /**
     * Create a single entity's table for this panel. The base default-panel
     * migrations call these one-per-file so each file stays the canonical
     * column source for its own table while sharing these definitions with the
     * generated per-panel schema. Entity is a base key: channels|members|
     * messages|reactions|attachments|pins|mentions|receipts.
     */
    public function createTable(Panel $panel, string $entity): void
    {
        $ids = $this->ids(panel: $panel);

        $this->schema($panel)->create($panel->table($entity), function (Blueprint $table) use ($panel, $ids, $entity): void {
            match ($entity) {
                'channels' => $this->defineChannels(table: $table, panel: $panel, ids: $ids),
                'members' => $this->defineMembers(table: $table, panel: $panel, ids: $ids),
                'messages' => $this->defineMessages(table: $table, panel: $panel, ids: $ids),
                'reactions' => $this->defineReactions(table: $table, panel: $panel, ids: $ids),
                'attachments' => $this->defineAttachments(table: $table, panel: $panel, ids: $ids),
                'pins' => $this->definePins(table: $table, panel: $panel, ids: $ids),
                'mentions' => $this->defineMentions(table: $table, panel: $panel, ids: $ids),
                'receipts' => $this->defineReceipts(table: $table, panel: $panel),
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
        $this->schema($panel)->dropIfExists($panel->table($entity));
    }

    /**
     * Create a per-kind typed stateful-extension child table for this panel
     * (Slice 4, Part A3) under the given physical table name. This is the GENERIC
     * mechanism a stateful extension kind's own package/migration calls —
     * `chatom.poll` (Slice 7) creates its `chatom_poll_extensions` table by handing
     * this builder its panel and the table name its panel table map / prefix
     * resolves. Mirrors createTable(): the builder owns the Schema::create + column
     * shape so the kind's migration stays a one-liner and the columns never drift.
     */
    public function createExtensionTable(Panel $panel, string $tableName): void
    {
        $this->schema($panel)->create($tableName, function (Blueprint $table) use ($panel): void {
            $this->defineExtensionTable(table: $table, panel: $panel);
        });
    }

    /**
     * Drop a stateful-extension child table — the down() counterpart of
     * createExtensionTable().
     */
    public function dropExtensionTable(string $tableName, ?Panel $panel = null): void
    {
        if ($panel instanceof Panel) {
            $this->schema($panel)->dropIfExists($tableName);

            return;
        }

        Schema::dropIfExists($tableName);
    }

    /**
     * Define the columns of a per-kind typed stateful-extension child table
     * (Slice 4, Part A3), modeled on the typed mono-FK Attachment / Reaction child
     * tables: a hard message_id FK + cascade + panel discriminator, NOT a
     * polymorphic chatom-owned morph. A kind's migration calls
     * createExtensionTable() (which wraps Schema::create around this); this method
     * is public so a consumer adding columns inside its own Schema::create can
     * reuse the canonical base shape.
     *
     * Columns:
     *   - key()                       per-panel id strategy primary key
     *   - panel                       discriminator (mirrors messages/attachments)
     *   - instance_id (string, index) matches the document node's `instanceId`;
     *                                 the join key the read surface merges state on
     *   - message_id (reference, FK)  cascadeOnDelete — the row dies with its message
     *   - version (smallint)          the node's schema version at write time
     *   - data (jsonb)                the instance's mutable/denormalized state
     *                                 (e.g. poll tallies); an action handler mutates
     *                                 this in Slice 6 — TODO(slice-6)
     *   - source_type / source_id     COLD, nullable, optional morph pointer to the
     *                                 CONSUMER's own model for the Q4 `reference`
     *                                 policy — NOT a chatom hot table, never FK'd
     *   - timestamps
     *   - unique(panel, message_id, instance_id)  one row per node instance, the
     *                                 idempotency seam AttachExtensions relies on
     *                                 (re-send / retry safe, like the reaction unique)
     */
    public function defineExtensionTable(Blueprint $table, Panel $panel): void
    {
        $ids = $this->ids(panel: $panel);

        $ids->key(table: $table);
        $this->panelDiscriminator(table: $table);
        $table->string('instance_id')->index();
        $ids->reference(table: $table, column: 'message_id');
        $table->smallInteger('version')->default(1);
        $table->json('data')->nullable();

        // The COLD, optional reference pointer to the consumer's OWN model (Q4
        // `reference`/`both` policy): nullable, never an FK to a chatom hot table,
        // re-hydrated by a consumer handler — not chatom core. TODO(slice-6): a
        // consumer handler reads source_type/source_id for live read-through.
        $table->string('source_type')->nullable();
        $table->string('source_id')->nullable();

        $table->timestamps();

        $table->unique(['panel', 'message_id', 'instance_id']);
        $table->index(['source_type', 'source_id']);

        $table->foreign('message_id')
            ->references('id')
            ->on($panel->table('messages'))
            ->cascadeOnDelete();
    }

    /**
     * Physical PostgreSQL/SQLite name of this panel's `receipt_key` unique
     * constraint. The store matches a unique violation to this name and to no other.
     */
    public function receiptKeyConstraint(Panel $panel): string
    {
        $name = $panel->table('receipts').'_receipt_key';

        if (strlen($name) <= 63) {
            return $name;
        }

        return 'rk_'.substr(hash('sha256', $name), 0, 16);
    }

    /**
     * D19 receipt row. The unique key is the resolved panel, actor, operation,
     * canonical target and caller key. The fingerprint is stored beside that key.
     * No response body and no expires_at.
     */
    public function defineReceipts(Blueprint $table, Panel $panel): void
    {
        $columns = ['panel_id', 'actor_namespace', 'actor_id', 'operation', 'target_key', 'client_key'];
        $mysql = $this->schema($panel)->getConnection()->getDriverName() === 'mysql';
        foreach ($columns as $column) {
            $definition = $table->string($column);

            if ($mysql) {
                // Match PostgreSQL/SQLite key identity, including case and trailing spaces.
                $definition->collation('utf8mb4_0900_bin');
            }
        }

        if ($mysql) {
            // Six full utf8mb4 VARCHAR(255) values exceed InnoDB's 3072-byte key limit.
            // Length framing is unambiguous; original values remain available for winner lookup.
            $parts = array_map(fn (string $column): string => "OCTET_LENGTH(`{$column}`), ':', `{$column}`", $columns);
            $table->binary('receipt_key_hash', length: 32, fixed: true)
                ->storedAs('UNHEX(SHA2(CONCAT('.implode(', ', $parts).'), 256))');
        }
        $table->unsignedTinyInteger('fingerprint_version');
        $table->char('fingerprint', 64);
        $table->enum('state', ['in_flight', 'committed', 'rolled_back']);
        $table->enum('outcome', ['created', 'unchanged'])->nullable();
        $table->string('resource_type')->nullable();
        $table->string('resource_id')->nullable();
        $table->string('delivery_intent_id')->nullable();
        $table->enum('retention', ['active', 'resource_deleted', 'resource_purged']);
        $table->unsignedInteger('attempt');
        $table->timestamps();

        $table->unique(
            columns: $mysql ? ['receipt_key_hash'] : $columns,
            name: $this->receiptKeyConstraint($panel),
        );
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
        $table->unsignedInteger('revision')->default(1);
        $table->unsignedInteger('next_message_position')->default(0);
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
        $table->unsignedInteger('revision')->default(1);
        $table->timestamp('joined_at');
        $table->timestamp('left_at')->nullable();
        $table->timestamp('muted_until')->nullable();
        $ids->reference(table: $table, column: 'last_read_message_id', nullable: true);
        $table->timestamp('last_read_at')->nullable();
        $table->unsignedInteger('last_read_position')->nullable();
        $table->unsignedInteger('unread_count')->default(0);
        $table->boolean('notifications')->default(true);
        $table->timestamps();

        $table->unique(['channel_id', 'user_id']);
        $table->index(['user_id', 'left_at']);
        $table->index(['channel_id', 'id'], $panel->table('members').'_roster_idx');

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
        $table->unsignedInteger('position');
        $table->string('position_source');
        $table->unsignedInteger('revision')->default(1);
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
        $table->index(['channel_id', 'position']);
        $table->unique(['channel_id', 'position']);
        $table->unique(['channel_id', 'sender_id', 'client_message_id']);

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
        $ids->reference(table: $table, column: 'message_id', nullable: true);

        $table->string('type');
        $table->string('url');
        $table->unsignedInteger('size_bytes');
        $table->string('name')->nullable();
        $table->json('meta')->nullable();
        $table->string('state')->default('finalized');
        $table->string('storage_key')->nullable();
        $table->string('storage_driver')->nullable();
        $table->string('channel_id')->nullable();
        $table->string('actor_namespace')->nullable();
        $table->string('actor_id')->nullable();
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

    private function createDeliveryLedger(Panel $panel): void
    {
        $schema = $this->schema($panel);
        $ids = $this->ids(panel: $panel);

        if (! $schema->hasTable($panel->table('outbox'))) {
            $schema->create($panel->table('outbox'), function (Blueprint $table) use ($ids): void {
                $ids->key(table: $table);
                $table->string('event_id')->unique();
                $this->panelDiscriminator(table: $table);
                $table->string('topic')->nullable();
                $table->string('event');
                $table->json('payload');
                $table->timestamp('available_at');
                $table->timestamp('dispatched_at')->nullable();
                $table->unsignedInteger('attempts')->default(0);
                $table->string('status')->default('open');
                $table->timestamps();
                $table->index(['status', 'available_at']);
            });
        }

        if (! $schema->hasTable($panel->table('webhook_endpoints'))) {
            $schema->create($panel->table('webhook_endpoints'), function (Blueprint $table) use ($ids): void {
                $ids->key(table: $table);
                $table->string('url');
                $table->json('events');
                $table->json('data_allowlist')->nullable();
                $table->text('signing_secret');
                $table->text('previous_signing_secret')->nullable();
                $table->unsignedInteger('secret_version')->default(1);
                $table->unsignedInteger('previous_secret_version')->nullable();
                $table->timestamp('previous_secret_expires_at')->nullable();
                $table->boolean('is_active')->default(true);
                $table->unsignedInteger('revision')->default(1);
                $this->panelDiscriminator(table: $table);
                $table->string('storage_connection')->nullable();
                $table->string('delivery_scope')->default('storage');
                $table->json('scope_allowlist')->nullable();
                $table->boolean('allow_cross_scope')->default(false);
                $table->boolean('allow_private_network')->default(false);
                $table->timestamp('revoked_at')->nullable();
                $table->timestamp('last_triggered_at')->nullable();
                $table->unsignedInteger('failure_count')->default(0);
                $table->timestamps();
            });
        }

        if (! $schema->hasTable($panel->table('webhook_deliveries'))) {
            $schema->create($panel->table('webhook_deliveries'), function (Blueprint $table) use ($panel, $ids): void {
                $ids->key(table: $table);
                $ids->reference(table: $table, column: 'endpoint_id');
                $table->string('event_id')->nullable();
                $table->string('destination_revision')->nullable();
                $table->string('event');
                $table->json('payload');
                $table->string('status');
                $table->unsignedInteger('attempts')->default(0);
                $table->timestamp('next_retry_at')->nullable();
                $table->text('last_error')->nullable();
                $table->string('lease_token')->nullable();
                $table->timestamp('lease_expires_at')->nullable();
                $table->string('failure_class')->nullable();
                $table->timestamps();
                $table->unique(
                    ['event_id', 'destination_revision'],
                    $panel->table('webhook_deliveries').'_event_destination_unique',
                );
                $table->foreign('endpoint_id')
                    ->references('id')
                    ->on($panel->table('webhook_endpoints'))
                    ->cascadeOnDelete();
            });
        }
    }

    /**
     * Physical tables this compiled panel must have after createAll().
     *
     * @return list<string>
     */
    public function expectedTables(Panel $panel): array
    {
        $tables = [
            $panel->table('channels'),
            $panel->table('messages'),
            $panel->table('mentions'),
            $panel->table('receipts'),
            $panel->table('outbox'),
            $panel->table('webhook_endpoints'),
            $panel->table('webhook_deliveries'),
        ];

        if ($panel->featureEnabled('participants')) {
            $tables[] = $panel->table('members');
        }

        if ($panel->featureEnabled('reactions')) {
            $tables[] = $panel->table('reactions');
        }

        if ($panel->featureEnabled('attachments')) {
            $tables[] = $panel->table('attachments');
        }

        if ($panel->featureEnabled('pins')) {
            $tables[] = $panel->table('pins');
        }

        return $tables;
    }

    /**
     * QRY-* index owners the doctor checks. Companion indexes are skipped when
     * their tables are absent.
     *
     * @return list<array{table: string, columns: list<string>, query: string, name?: string}>
     */
    public function operationalIndexes(Panel $panel): array
    {
        $indexes = [
            [
                'table' => $panel->table('messages'),
                'columns' => ['channel_id', 'position'],
                'query' => 'QRY-HISTORY-FIRST',
            ],
            [
                'table' => $panel->table('outbox'),
                'columns' => ['status', 'available_at'],
                'query' => 'QRY-OUTBOX-DUE',
            ],
        ];

        if ($panel->featureEnabled('participants')) {
            $indexes[] = [
                'table' => $panel->table('members'),
                'columns' => ['user_id', 'left_at'],
                'query' => 'QRY-CHANNEL-LIST',
            ];
            $indexes[] = [
                'table' => $panel->table('members'),
                'columns' => ['channel_id', 'id'],
                'name' => $panel->table('members').'_roster_idx',
                'query' => 'QRY-MEMBERSHIP',
            ];
        }

        if ($panel->featureEnabled('reactions')) {
            $indexes[] = [
                'table' => $panel->table('reactions'),
                'columns' => ['message_id', 'user_id', 'emoji'],
                'query' => 'QRY-REACTION',
            ];
        }

        if ($panel->featureEnabled('pins')) {
            $indexes[] = [
                'table' => $panel->table('pins'),
                'columns' => ['channel_id', 'message_id'],
                'query' => 'QRY-PIN',
            ];
        }

        return $indexes;
    }

    private function schema(Panel $panel): SchemaBuilder
    {
        return PanelTransaction::schema($panel);
    }

    private function ids(Panel $panel): IdStrategy
    {
        return app(IdStrategyResolver::class)->resolve($panel->idStrategyKey());
    }
}
