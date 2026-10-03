<?php

declare(strict_types=1);

use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Data\StorageSettings;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Forum\ForumPlugin;
use Chatom\Forum\ForumServiceProvider;
use Chatom\Forum\ForumSpaceProvider;
use Chatom\Forum\Internal\Models\ForumAttachment;
use Chatom\Forum\Internal\Models\ForumChannel;
use Chatom\Forum\Internal\Models\ForumMember;
use Chatom\Forum\Internal\Models\ForumMention;
use Chatom\Forum\Internal\Models\ForumMessage;
use Chatom\Forum\Internal\Models\ForumReaction;
use Chatom\Messages\Models\Message;
use Chatom\Plugins\Plugins;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

/**
 * Pins forum-P1: the forum gets its OWN chatom space ('forum', D12) so its
 * channels/posts/members/reactions/mentions/attachments live in isolated forum_*
 * tables — fully separate from the default chat messenger. Covers the four
 * acceptance criteria:
 *  1. SpaceRegistry resolves a 'forum' space with an explicit table map and a
 *     CONCRETE model map (D13, no runtime-$table).
 *  2. The forum space conversational tables are created via SchemaFixtures
 *     (ordered before the forum side-tables) and apply on SQLite.
 *  3. config('chatom-forum.space') exists (default 'forum') and is the single source.
 *  4. Existing forum behaviour stays green (the side-tables still target the
 *     default channels/messages — re-pointing is P2).
 */
uses(RefreshDatabase::class);

it('resolves the forum space from the registry by its config name', function (): void {
    $registry = app(SpaceRegistry::class);

    expect($registry->has('forum'))->toBeTrue();

    $space = $registry->get('forum');

    expect($space)->toBeInstanceOf(Space::class)
        ->and($space->getId())->toBe('forum')
        ->and($space->channelTypeKey())->toBe(ForumServiceProvider::TYPE);
});

it('exposes the forum space name via config as the single source', function (): void {
    expect(config('chatom-forum.space'))->toBe('forum')
        // The migration and the space provider both read this one key.
        ->and(app(SpaceRegistry::class)->get((string) config('chatom-forum.space'))->getId())
        ->toBe('forum');
});

it('maps every forum conversational entity to a forum_* table', function (): void {
    $space = app(SpaceRegistry::class)->get('forum');

    expect($space->table('channels'))->toBe('chatom_forum_channels')
        ->and($space->table('members'))->toBe('chatom_forum_members')
        ->and($space->table('messages'))->toBe('chatom_forum_messages')
        ->and($space->table('reactions'))->toBe('chatom_forum_reactions')
        ->and($space->table('attachments'))->toBe('chatom_forum_attachments')
        ->and($space->table('mentions'))->toBe('chatom_forum_mentions');
});

it('binds CONCRETE per-space models (D13, no runtime $table) to the forum space', function (): void {
    $space = app(SpaceRegistry::class)->get('forum');

    expect($space->model('channel'))->toBe(ForumChannel::class)
        ->and($space->model('member'))->toBe(ForumMember::class)
        ->and($space->model('message'))->toBe(ForumMessage::class)
        ->and($space->model('reaction'))->toBe(ForumReaction::class)
        ->and($space->model('attachment'))->toBe(ForumAttachment::class)
        ->and($space->model('mention'))->toBe(ForumMention::class);

    // The concrete models resolve their table through the space — not a runtime
    // $table footgun — so a job/broadcast/Scout rehydrate to the forum_* schema.
    expect((new ForumChannel)->getTable())->toBe('chatom_forum_channels')
        ->and((new ForumMessage)->getTable())->toBe('chatom_forum_messages')
        ->and((new ForumMember)->getTable())->toBe('chatom_forum_members');
});

it('uses the uuid7 id strategy matching the channels key type', function (): void {
    $space = app(SpaceRegistry::class)->get('forum');

    expect($space->idStrategyKey())->toBe('uuid7')
        ->and((new ForumChannel)->getKeyType())->toBe('string')
        ->and((new ForumChannel)->getIncrementing())->toBeFalse();
});

it('creates the forum space conversational tables via the migration on SQLite', function (): void {
    // RefreshDatabase already ran the forum space migration (SchemaFixtures).
    expect(Schema::hasTable('chatom_forum_channels'))->toBeTrue()
        ->and(Schema::hasTable('chatom_forum_members'))->toBeTrue()
        ->and(Schema::hasTable('chatom_forum_messages'))->toBeTrue()
        ->and(Schema::hasTable('chatom_forum_reactions'))->toBeTrue()
        ->and(Schema::hasTable('chatom_forum_attachments'))->toBeTrue()
        ->and(Schema::hasTable('chatom_forum_mentions'))->toBeTrue()
        ->and(Schema::hasTable('chatom_forum_receipts'))->toBeTrue()
        ->and(Schema::hasTable('chatom_receipts'))->toBeTrue()
        ->and(app(SpaceRegistry::class)->get('forum')->table('receipts'))->toBe('chatom_forum_receipts');
});

it('carries the canonical space schema on the forum tables', function (): void {
    expect(Schema::hasColumn('chatom_forum_channels', 'space'))->toBeFalse()
        ->and(Schema::hasColumn('chatom_forum_messages', 'space'))->toBeFalse()
        ->and(Schema::hasColumns('chatom_forum_messages', [
            'channel_id',
            'sender_type',
            'sender_id',
            'reply_to_id',
            'client_message_id',
            'reaction_summary',
        ]))->toBeTrue();

    // title/locked_at are an ADDITIVE migration on top of the canonical
    // SchemaFixtures channels schema. The default space gains them via core's
    // add_title_and_locked_at_to_chatom_channels; the forum space gains them on its
    // own forum_channels via the P2 add_title_and_locked_at_to_forum_channels
    // migration (folding them into the builder would double-add on the default space).
    // A forum topic always carries a title, so they MUST be present here.
    expect(Schema::hasColumn('chatom_forum_channels', 'title'))->toBeTrue()
        ->and(Schema::hasColumn('chatom_forum_channels', 'locked_at'))->toBeTrue();
});

it('creates the same table set for a space with the pins feature off (schema does not depend on features)', function (): void {
    // D-P07-03: every space owns the same schema, so the disabled pins feature only stops the code from using the table.
    expect(Schema::hasTable('chatom_forum_pins'))->toBeTrue()
        ->and(app(SpaceRegistry::class)->get('forum')->featureEnabled('pins'))->toBeFalse();
});

it('persists a forum post round-trip through the isolated forum_* schema', function (): void {
    $channel = ForumChannel::query()->create([
        'type' => ForumServiceProvider::TYPE,
        'created_by_type' => 'user', 'created_by_id' => 'd3d4e2cb-8e0c-ea66-8cc2-1379ac3a7686',
        'name' => 'Release planning',
    ]);

    $message = ForumMessage::query()->create([
        'channel_id' => $channel->getKey(),
        'position' => 1,
        'position_source' => 'backfill',
        'revision' => 1,
        'sender_type' => 'user', 'sender_id' => 'd3d4e2cb-8e0c-ea66-8cc2-1379ac3a7686',
        'type' => 'regular',
        'status' => 'sent',
    ]);

    // The rows physically live in the forum_* tables — isolation is real, not a
    // string. The default-space schema stays empty.
    expect(ForumMessage::query()->getQuery()->from)->toBe('chatom_forum_messages')
        ->and(ForumMessage::query()->whereKey($message->getKey())->exists())->toBeTrue()
        ->and(Channel::query()->count())->toBe(0)
        ->and(Message::query()->count())->toBe(0);
});

it('registers the forum space once through the plugin graph (idempotent)', function (): void {
    // Re-running register() against an already-registered plugin list must NOT add the plugin twice.
    (new ForumServiceProvider(app()))->register();

    expect(array_keys(Plugins::registered(app()), ForumPlugin::class, true))->toHaveCount(1)
        ->and(array_filter(app(RuntimeDefinitions::class)->plugins->spaces, fn (string $p): bool => $p === ForumSpaceProvider::class))->toHaveCount(1)
        ->and(config('chatom.spaces'))->not->toContain(ForumSpaceProvider::class);
});

it('keeps the default space resolving alongside the forum space', function (): void {
    $registry = app(SpaceRegistry::class);

    // Registering the forum space never clobbers the default — both coexist.
    expect($registry->has('default'))->toBeTrue()
        ->and($registry->default()->getId())->toBe('default')
        // The base default-space models stay on the shared schema (P2 has not
        // re-pointed the forum side-tables yet).
        ->and((new (app(StorageSettings::class)->model('channel')))->getTable())->toBe('chatom_channels')
        ->and((new (app(StorageSettings::class)->model('message')))->getTable())->toBe('chatom_messages');
});
