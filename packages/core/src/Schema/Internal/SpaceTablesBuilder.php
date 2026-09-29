<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal;

use Chatom\Plugins\LegacyRegistration;
use Chatom\Schema\Contracts\IdStrategy;
use Chatom\Schema\IdStrategyResolver;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Space;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder as SchemaBuilder;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * The single source of truth for a chat space's per-space table definitions
 * (F9/D2/D12). Every table is parameterised by a Space: physical names come from
 * the space table map (or its prefix, or the global default), the key/reference
 * column shape comes from the space's IdStrategy, and feature flags decide which
 * tables exist at all. The base default-space migrations delegate here so there
 * is one definition for both the shipped chatom_* schema and any generated
 * per-space schema — no drift.
 *
 * D2 scope: this builds ONLY the base per-space tables. Custom domain columns are
 * the consumer's job via their own follow-up migrations. The outbox and registered companion tables follow the space storage scope.
 */
final class SpaceTablesBuilder
{
    /**
     * Create every table this space needs, in dependency order, honouring its
     * feature flags. members/reactions/pins are gated; channels,
     * messages, mentions and receipts are always present.
     */
    public function createAll(Space $space): void
    {
        $schema = $this->schema($space);
        $ids = $this->ids(space: $space);

        $schema->create($space->table('channels'), function (Blueprint $table) use ($space, $ids): void {
            $this->defineChannels(table: $table, space: $space, ids: $ids);
        });

        if ($space->featureEnabled('members')) {
            $schema->create($space->table('members'), function (Blueprint $table) use ($space, $ids): void {
                $this->defineMembers(table: $table, space: $space, ids: $ids);
            });
        }

        $schema->create($space->table('messages'), function (Blueprint $table) use ($space, $ids): void {
            $this->defineMessages(table: $table, space: $space, ids: $ids);
        });

        if ($space->featureEnabled('reactions')) {
            $schema->create($space->table('reactions'), function (Blueprint $table) use ($space, $ids): void {
                $this->defineReactions(table: $table, space: $space, ids: $ids);
            });
        }

        if ($space->featureEnabled('pins')) {
            $schema->create($space->table('pins'), function (Blueprint $table) use ($space, $ids): void {
                $this->definePins(table: $table, space: $space, ids: $ids);
            });
        }

        $schema->create($space->table('mentions'), function (Blueprint $table) use ($space, $ids): void {
            $this->defineMentions(table: $table, space: $space, ids: $ids);
        });

        $schema->create($space->table('receipts'), function (Blueprint $table) use ($space): void {
            $this->defineReceipts(table: $table, space: $space);
        });

        $this->createOutbox(space: $space);
        foreach (LegacyRegistration::spaceSchemas(app()) as $contributor) {
            $contributor->create($space);
        }
    }

    /**
     * Drop every table this space owns, in reverse dependency order. Each drop is
     * guarded so a space whose feature set changed can still be torn down.
     */
    public function dropAll(Space $space): void
    {
        $schema = $this->schema($space);
        foreach (array_reverse(iterator_to_array(LegacyRegistration::spaceSchemas(app()))) as $contributor) {
            $contributor->drop($space);
        }
        $schema->dropIfExists($space->table('outbox'));
        $schema->dropIfExists($space->table('receipts'));
        $schema->dropIfExists($space->table('mentions'));
        $schema->dropIfExists($space->table('pins'));
        $schema->dropIfExists($space->table('reactions'));
        $schema->dropIfExists($space->table('messages'));
        $schema->dropIfExists($space->table('members'));
        $schema->dropIfExists($space->table('channels'));
    }

    /**
     * Create a single entity's table for this space. The base default-space
     * migrations call these one-per-file so each file stays the canonical
     * column source for its own table while sharing these definitions with the
     * generated per-space schema. Entity is a base key: channels|members|
     * messages|reactions|pins|mentions|receipts.
     */
    public function createTable(Space $space, string $entity): void
    {
        foreach (LegacyRegistration::spaceSchemas(app()) as $contributor) {
            if ($contributor->createsEntity($entity)) {
                $contributor->createEntity($space, $entity);

                return;
            }
        }
        $ids = $this->ids(space: $space);

        $this->schema($space)->create($space->table($entity), function (Blueprint $table) use ($space, $ids, $entity): void {
            match ($entity) {
                'channels' => $this->defineChannels(table: $table, space: $space, ids: $ids),
                'members' => $this->defineMembers(table: $table, space: $space, ids: $ids),
                'messages' => $this->defineMessages(table: $table, space: $space, ids: $ids),
                'reactions' => $this->defineReactions(table: $table, space: $space, ids: $ids),
                'pins' => $this->definePins(table: $table, space: $space, ids: $ids),
                'mentions' => $this->defineMentions(table: $table, space: $space, ids: $ids),
                'receipts' => $this->defineReceipts(table: $table, space: $space),
                default => throw new InvalidArgumentException("Unknown chatom space entity [{$entity}]."),
            };
        });
    }

    /**
     * Drop a single entity's table for this space — the down() counterpart of
     * createTable().
     */
    public function dropTable(Space $space, string $entity): void
    {
        foreach (LegacyRegistration::spaceSchemas(app()) as $contributor) {
            if ($contributor->createsEntity($entity)) {
                $contributor->dropEntity($space, $entity);

                return;
            }
        }
        $this->schema($space)->dropIfExists($space->table($entity));
    }

    /**
     * Create a per-kind typed stateful-extension child table for this space
     * (Slice 4, Part A3) under the given physical table name. This is the GENERIC
     * mechanism a stateful extension-node's own package/migration calls —
     * `chatom.poll` (Slice 7) creates its `chatom_poll_extensions` table by handing
     * this builder its space and the table name its space table map / prefix
     * resolves. Mirrors createTable(): the builder owns the Schema::create + column
     * shape so the kind's migration stays a one-liner and the columns never drift.
     */
    public function createExtensionTable(Space $space, string $tableName): void
    {
        $this->schema($space)->create($tableName, function (Blueprint $table) use ($space): void {
            $this->defineExtensionTable(table: $table, space: $space);
        });
    }

    /**
     * Drop a stateful-extension child table — the down() counterpart of
     * createExtensionTable().
     */
    public function dropExtensionTable(string $tableName, ?Space $space = null): void
    {
        if ($space instanceof Space) {
            $this->schema($space)->dropIfExists($tableName);

            return;
        }

        Schema::dropIfExists($tableName);
    }

    /**
     * Define the columns of a per-kind typed stateful-extension child table
     * (Slice 4, Part A3), modeled on the typed mono-FK child
     * tables: a hard message_id FK + cascade + space discriminator, NOT a
     * polymorphic chatom-owned morph. A kind's migration calls
     * createExtensionTable() (which wraps Schema::create around this); this method
     * is public so a consumer adding columns inside its own Schema::create can
     * reuse the canonical base shape.
     *
     * Columns:
     *   - key()                       per-space id strategy primary key
     *   - space                       discriminator (mirrors messages/child rows)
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
     *   - unique(space, message_id, instance_id)  one row per node instance, the
     *                                 idempotency seam PersistExtensionNodeState relies on
     *                                 (re-send / retry safe, like the reaction unique)
     */
    public function defineExtensionTable(Blueprint $table, Space $space): void
    {
        $ids = $this->ids(space: $space);

        $ids->key(table: $table);
        $this->spaceDiscriminator(table: $table);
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

        $table->unique(['space', 'message_id', 'instance_id']);
        $table->index(['source_type', 'source_id']);

        $table->foreign('message_id')
            ->references('id')
            ->on($space->table('messages'))
            ->cascadeOnDelete();
    }

    /**
     * Physical PostgreSQL/SQLite name of this space's `receipt_key` unique
     * constraint. The store matches a unique violation to this name and to no other.
     */
    public function receiptKeyConstraint(Space $space): string
    {
        $name = $space->table('receipts').'_receipt_key';

        if (strlen($name) <= 63) {
            return $name;
        }

        return 'rk_'.substr(hash('sha256', $name), 0, 16);
    }

    /**
     * D19 receipt row. The unique key is the resolved space, actor, operation,
     * canonical target and caller key. The fingerprint is stored beside that key.
     * No response body and no expires_at.
     */
    public function defineReceipts(Blueprint $table, Space $space): void
    {
        $columns = ['space', 'actor_namespace', 'actor_id', 'operation', 'target_key', 'client_key'];
        $mysql = $this->schema($space)->getConnection()->getDriverName() === 'mysql';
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
            name: $this->receiptKeyConstraint($space),
        );
    }

    private function defineChannels(Blueprint $table, Space $space, IdStrategy $ids): void
    {
        $ids->key(table: $table);
        $this->spaceDiscriminator(table: $table);

        $table->string('type')->index();
        $table->string('name')->nullable();
        $table->text('description')->nullable();
        $table->string('avatar_url')->nullable();
        $ids->actor(table: $table, column: 'created_by');
        $table->json('settings')->nullable();
        $this->extraData(table: $table, space: $space);
        $table->boolean('frozen')->default(false);
        $table->unsignedInteger('revision')->default(1);
        $table->unsignedInteger('next_message_position')->default(0);
        $ids->reference(table: $table, column: 'last_message_id', nullable: true);
        $table->timestamp('last_message_at')->nullable()->index();
        $table->unsignedInteger('member_count')->default(0);
        $table->timestamp('archived_at')->nullable();
        $table->softDeletes();
        $table->timestamps();

        $table->index(['space', 'type']);
        $table->index(['space', 'last_message_at']);
    }

    private function defineMembers(Blueprint $table, Space $space, IdStrategy $ids): void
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
        $table->index(['channel_id', 'id'], $space->table('members').'_roster_idx');

        $table->foreign('channel_id')
            ->references('id')
            ->on($space->table('channels'))
            ->cascadeOnDelete();
    }

    private function defineMessages(Blueprint $table, Space $space, IdStrategy $ids): void
    {
        $ids->key(table: $table);
        $this->spaceDiscriminator(table: $table);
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
        $this->extraData(table: $table, space: $space);
        $table->timestamp('edited_at')->nullable();
        $table->softDeletes();
        $table->timestamps();

        $table->index(['channel_id', 'created_at']);
        $table->index(['channel_id', 'position']);
        $table->unique(['channel_id', 'position']);
        $table->unique(['channel_id', 'sender_id', 'client_message_id']);

        $table->foreign('channel_id')
            ->references('id')
            ->on($space->table('channels'))
            ->cascadeOnDelete();
    }

    private function defineReactions(Blueprint $table, Space $space, IdStrategy $ids): void
    {
        $ids->key(table: $table);
        $ids->reference(table: $table, column: 'message_id');
        $ids->actor(table: $table, column: 'user_id');

        $table->string('emoji');
        $table->timestamp('created_at')->nullable();

        $table->unique(['message_id', 'user_id', 'emoji']);

        $table->foreign('message_id')
            ->references('id')
            ->on($space->table('messages'))
            ->cascadeOnDelete();
    }

    private function definePins(Blueprint $table, Space $space, IdStrategy $ids): void
    {
        $ids->key(table: $table);
        $ids->reference(table: $table, column: 'channel_id');
        $ids->reference(table: $table, column: 'message_id');
        $ids->actor(table: $table, column: 'pinned_by');

        $table->timestamp('pinned_at');

        $table->unique(['channel_id', 'message_id']);

        $table->foreign('channel_id')
            ->references('id')
            ->on($space->table('channels'))
            ->cascadeOnDelete();

        $table->foreign('message_id')
            ->references('id')
            ->on($space->table('messages'))
            ->cascadeOnDelete();
    }

    private function defineMentions(Blueprint $table, Space $space, IdStrategy $ids): void
    {
        $ids->key(table: $table);
        $ids->reference(table: $table, column: 'message_id');
        $ids->actor(table: $table, column: 'user_id');

        $table->timestamp('created_at')->nullable();

        $table->unique(['message_id', 'user_id']);

        $table->foreign('message_id')
            ->references('id')
            ->on($space->table('messages'))
            ->cascadeOnDelete();
    }

    /**
     * The default-space discriminator column, identical to ChatomSchema::space().
     */
    private function spaceDiscriminator(Blueprint $table): void
    {
        $table->string(column: 'space')->default(value: 'default')->index();
    }

    /**
     * The optional extra_data jsonb escape hatch, gated per space (D4). Mirrors
     * ChatomSchema::extraData(): the default space keeps extra_data enabled.
     */
    private function extraData(Blueprint $table, Space $space): void
    {
        if (! $space->featureEnabled('extra_data')) {
            return;
        }

        $table->json(column: 'extra_data')->nullable();
    }

    private function createOutbox(Space $space): void
    {
        $schema = $this->schema($space);
        $ids = $this->ids(space: $space);

        if (! $schema->hasTable($space->table('outbox'))) {
            $schema->create($space->table('outbox'), function (Blueprint $table) use ($ids): void {
                $ids->key(table: $table);
                $table->string('event_id')->unique();
                $this->spaceDiscriminator(table: $table);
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

    }

    /**
     * Physical tables this compiled space must have after createAll().
     *
     * @return list<string>
     */
    public function expectedTables(Space $space): array
    {
        $tables = [
            $space->table('channels'),
            $space->table('messages'),
            $space->table('mentions'),
            $space->table('receipts'),
            $space->table('outbox'),
        ];

        if ($space->featureEnabled('members')) {
            $tables[] = $space->table('members');
        }

        if ($space->featureEnabled('reactions')) {
            $tables[] = $space->table('reactions');
        }

        if ($space->featureEnabled('pins')) {
            $tables[] = $space->table('pins');
        }

        foreach (LegacyRegistration::spaceSchemas(app()) as $contributor) {
            $tables = [...$tables, ...$contributor->expectedTables($space)];
        }

        return $tables;
    }

    /**
     * QRY-* index owners the doctor checks. Companion indexes are skipped when
     * their tables are absent.
     *
     * @return list<array{table: string, columns: list<string>, query: string, name?: string}>
     */
    public function operationalIndexes(Space $space): array
    {
        $indexes = [
            [
                'table' => $space->table('messages'),
                'columns' => ['channel_id', 'position'],
                'query' => 'QRY-HISTORY-FIRST',
            ],
            [
                'table' => $space->table('outbox'),
                'columns' => ['status', 'available_at'],
                'query' => 'QRY-OUTBOX-DUE',
            ],
        ];

        if ($space->featureEnabled('members')) {
            $indexes[] = [
                'table' => $space->table('members'),
                'columns' => ['user_id', 'left_at'],
                'query' => 'QRY-CHANNEL-LIST',
            ];
            $indexes[] = [
                'table' => $space->table('members'),
                'columns' => ['channel_id', 'id'],
                'name' => $space->table('members').'_roster_idx',
                'query' => 'QRY-MEMBERSHIP',
            ];
        }

        if ($space->featureEnabled('reactions')) {
            $indexes[] = [
                'table' => $space->table('reactions'),
                'columns' => ['message_id', 'user_id', 'emoji'],
                'query' => 'QRY-REACTION',
            ];
        }

        if ($space->featureEnabled('pins')) {
            $indexes[] = [
                'table' => $space->table('pins'),
                'columns' => ['channel_id', 'message_id'],
                'query' => 'QRY-PIN',
            ];
        }

        foreach (LegacyRegistration::spaceSchemas(app()) as $contributor) {
            $indexes = [...$indexes, ...$contributor->operationalIndexes($space)];
        }

        return $indexes;
    }

    private function schema(Space $space): SchemaBuilder
    {
        return app(SpaceTransactions::class)->schema($space->spaceId());
    }

    private function ids(Space $space): IdStrategy
    {
        return app(IdStrategyResolver::class)->resolve($space->idStrategyKey());
    }
}
