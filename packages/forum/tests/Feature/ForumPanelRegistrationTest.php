<?php

declare(strict_types=1);

use Chatom\Channels\Models\Channel;
use Chatom\Forum\ForumPanelProvider;
use Chatom\Forum\ForumServiceProvider;
use Chatom\Forum\Internal\Models\ForumAttachment;
use Chatom\Forum\Internal\Models\ForumChannel;
use Chatom\Forum\Internal\Models\ForumMember;
use Chatom\Forum\Internal\Models\ForumMention;
use Chatom\Forum\Internal\Models\ForumMessage;
use Chatom\Forum\Internal\Models\ForumReaction;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Panel;
use Chatom\Spaces\PanelRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

/**
 * Pins forum-P1: the forum gets its OWN chatom panel ('forum', D12) so its
 * channels/posts/members/reactions/mentions/attachments live in isolated forum_*
 * tables — fully separate from the default chat messenger. Covers the four
 * acceptance criteria:
 *  1. PanelRegistry resolves a 'forum' panel with an explicit table map and a
 *     CONCRETE model map (D13, no runtime-$table).
 *  2. The forum panel conversational tables are created via PanelTablesBuilder
 *     (ordered before the forum side-tables) and apply on SQLite.
 *  3. config('chatom-forum.panel') exists (default 'forum') and is the single source.
 *  4. Existing forum behaviour stays green (the side-tables still target the
 *     default channels/messages — re-pointing is P2).
 */
uses(RefreshDatabase::class);

it('resolves the forum panel from the registry by its config name', function (): void {
    $registry = app(PanelRegistry::class);

    expect($registry->has('forum'))->toBeTrue();

    $panel = $registry->get('forum');

    expect($panel)->toBeInstanceOf(Panel::class)
        ->and($panel->getId())->toBe('forum')
        ->and($panel->channelTypeKey())->toBe(ForumServiceProvider::TYPE);
});

it('exposes the forum panel name via config as the single source', function (): void {
    expect(config('chatom-forum.panel'))->toBe('forum')
        // The migration and the panel provider both read this one key.
        ->and(app(PanelRegistry::class)->get((string) config('chatom-forum.panel'))->getId())
        ->toBe('forum');
});

it('maps every forum conversational entity to a forum_* table', function (): void {
    $panel = app(PanelRegistry::class)->get('forum');

    expect($panel->table('channels'))->toBe('forum_channels')
        ->and($panel->table('members'))->toBe('forum_members')
        ->and($panel->table('messages'))->toBe('forum_messages')
        ->and($panel->table('reactions'))->toBe('forum_reactions')
        ->and($panel->table('attachments'))->toBe('forum_attachments')
        ->and($panel->table('mentions'))->toBe('forum_mentions');
});

it('binds CONCRETE per-panel models (D13, no runtime $table) to the forum panel', function (): void {
    $panel = app(PanelRegistry::class)->get('forum');

    expect($panel->model('channel'))->toBe(ForumChannel::class)
        ->and($panel->model('member'))->toBe(ForumMember::class)
        ->and($panel->model('message'))->toBe(ForumMessage::class)
        ->and($panel->model('reaction'))->toBe(ForumReaction::class)
        ->and($panel->model('attachment'))->toBe(ForumAttachment::class)
        ->and($panel->model('mention'))->toBe(ForumMention::class);

    // The concrete models resolve their table through the panel — not a runtime
    // $table footgun — so a job/broadcast/Scout rehydrate to the forum_* schema.
    expect((new ForumChannel)->getTable())->toBe('forum_channels')
        ->and((new ForumMessage)->getTable())->toBe('forum_messages')
        ->and((new ForumMember)->getTable())->toBe('forum_members');
});

it('uses the uuid7 id strategy matching the channels key type', function (): void {
    $panel = app(PanelRegistry::class)->get('forum');

    expect($panel->idStrategyKey())->toBe('uuid7')
        ->and((new ForumChannel)->getKeyType())->toBe('string')
        ->and((new ForumChannel)->getIncrementing())->toBeFalse();
});

it('creates the forum panel conversational tables via the migration on SQLite', function (): void {
    // RefreshDatabase already ran the forum panel migration (PanelTablesBuilder).
    expect(Schema::hasTable('forum_channels'))->toBeTrue()
        ->and(Schema::hasTable('forum_members'))->toBeTrue()
        ->and(Schema::hasTable('forum_messages'))->toBeTrue()
        ->and(Schema::hasTable('forum_reactions'))->toBeTrue()
        ->and(Schema::hasTable('forum_attachments'))->toBeTrue()
        ->and(Schema::hasTable('forum_mentions'))->toBeTrue()
        ->and(Schema::hasTable('forum_receipts'))->toBeTrue()
        ->and(Schema::hasTable('chatom_receipts'))->toBeTrue()
        ->and(app(PanelRegistry::class)->get('forum')->table('receipts'))->toBe('forum_receipts');
});

it('carries the canonical panel schema on the forum tables', function (): void {
    expect(Schema::hasColumn('forum_channels', 'panel'))->toBeTrue()
        ->and(Schema::hasColumn('forum_messages', 'panel'))->toBeTrue()
        ->and(Schema::hasColumns('forum_messages', [
            'channel_id',
            'sender_id',
            'reply_to_id',
            'client_message_id',
            'reaction_summary',
        ]))->toBeTrue();

    // title/locked_at are an ADDITIVE migration on top of the canonical
    // PanelTablesBuilder channels schema. The default panel gains them via core's
    // add_title_and_locked_at_to_chatom_channels; the forum panel gains them on its
    // own forum_channels via the P2 add_title_and_locked_at_to_forum_channels
    // migration (folding them into the builder would double-add on the default panel).
    // A forum topic always carries a title, so they MUST be present here.
    expect(Schema::hasColumn('forum_channels', 'title'))->toBeTrue()
        ->and(Schema::hasColumn('forum_channels', 'locked_at'))->toBeTrue();
});

it('does NOT create a forum_pins table — pins are not a forum facet', function (): void {
    // The panel disables the pins feature, so PanelTablesBuilder skips its table
    // and never falls back to the shared default chatom_pins.
    expect(Schema::hasTable('forum_pins'))->toBeFalse()
        ->and(app(PanelRegistry::class)->get('forum')->featureEnabled('pins'))->toBeFalse();
});

it('persists a forum post round-trip through the isolated forum_* schema', function (): void {
    $channel = ForumChannel::query()->create([
        'type' => ForumServiceProvider::TYPE,
        'created_by' => 'd3d4e2cb-8e0c-ea66-8cc2-1379ac3a7686',
        'name' => 'Release planning',
    ]);

    $message = ForumMessage::query()->create([
        'channel_id' => $channel->getKey(),
        'position' => 1,
        'position_source' => 'backfill',
        'revision' => 1,
        'sender_id' => 'd3d4e2cb-8e0c-ea66-8cc2-1379ac3a7686',
        'type' => 'regular',
        'status' => 'sent',
    ]);

    // The rows physically live in the forum_* tables — isolation is real, not a
    // string. The default-panel schema stays empty.
    expect(ForumMessage::query()->getQuery()->from)->toBe('forum_messages')
        ->and(ForumMessage::query()->whereKey($message->getKey())->exists())->toBeTrue()
        ->and(Channel::query()->count())->toBe(0)
        ->and(Message::query()->count())->toBe(0);
});

it('leaves the forum panel registration config-cache safe (idempotent push)', function (): void {
    // Re-running register() against an already-populated config map must NOT add a
    // duplicate provider — mirroring how the channel-type push de-dupes.
    (new ForumServiceProvider(app()))->register();

    $panels = config('chatom.panels');

    expect(array_filter($panels, fn (string $p): bool => $p === ForumPanelProvider::class))
        ->toHaveCount(1);
});

it('keeps the default panel resolving alongside the forum panel', function (): void {
    $registry = app(PanelRegistry::class);

    // Registering the forum panel never clobbers the default — both coexist.
    expect($registry->has('default'))->toBeTrue()
        ->and($registry->default()->getId())->toBe('default')
        // The base default-panel models stay on the shared schema (P2 has not
        // re-pointed the forum side-tables yet).
        ->and((new Channel)->getTable())->toBe(config('chatom.table_names.channels'))
        ->and((new Message)->getTable())->toBe(config('chatom.table_names.messages'));
});
