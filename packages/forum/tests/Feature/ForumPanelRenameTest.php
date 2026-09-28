<?php

declare(strict_types=1);

use Chatom\Forum\ForumServiceProvider;
use Chatom\Forum\Models\Panel\ForumChannel;
use Chatom\Forum\Models\Panel\ForumMessage;
use Chatom\Forum\Tests\Support\RenamesForumPanel;
use Chatom\Models\Channels\Channel as DefaultChannel;
use Chatom\Models\Messages\Message as DefaultMessage;
use Chatom\Panels\PanelRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

/**
 * Proves config('chatom-forum.panel') is the REAL single source for the forum's own panel name
 * — not a value read in some places and hardcoded to 'forum' in others. RenamesForumPanel
 * flips the config to a dedicated 'community' name, forgets the PanelRegistry singleton so
 * the provider re-maps from config, and builds the renamed panel's tables via the same
 * PanelTablesBuilder path the forum panel migration uses. Every forum reference then
 * re-points to community_*; a hardcoded 'forum' anywhere would fail one of these.
 *
 * (Pest forbids binding a second concrete TestCase onto a Feature file, so the rename runs
 * in the test body atop the shared harness rather than via a per-file defineEnvironment.)
 */
uses(RefreshDatabase::class);

// ===========================================================================
// Provider id + table map follow config
// ===========================================================================

it('re-points the forum panel provider id and table map to the config name', function (): void {
    $registry = RenamesForumPanel::to('community');

    expect($registry->has('community'))->toBeTrue()
        // The old default name is NOT registered — the rename re-points, not duplicates.
        ->and($registry->has('forum'))->toBeFalse();

    $panel = $registry->get('community');

    expect($panel->getId())->toBe('community')
        ->and($panel->channelTypeKey())->toBe(ForumServiceProvider::TYPE)
        ->and($panel->table('channels'))->toBe('community_channels')
        ->and($panel->table('members'))->toBe('community_members')
        ->and($panel->table('messages'))->toBe('community_messages')
        ->and($panel->table('reactions'))->toBe('community_reactions')
        ->and($panel->table('attachments'))->toBe('community_attachments')
        ->and($panel->table('mentions'))->toBe('community_mentions');
});

// ===========================================================================
// The CONCRETE per-panel models follow config (proving NOT a hardcoded 'forum')
// ===========================================================================

it('re-points the concrete per-panel models getTable() to the config name', function (): void {
    // Before the rename the models resolve the default forum_* names.
    expect((new ForumMessage)->getTable())->toBe('forum_messages')
        ->and((new ForumChannel)->getTable())->toBe('forum_channels');

    RenamesForumPanel::to('community');

    // chatomPanelName() reads config('chatom-forum.panel'), so getTable() follows the rename —
    // a hardcoded 'forum' here would still resolve forum_messages and fail.
    expect((new ForumMessage)->getTable())->toBe('community_messages')
        ->and((new ForumChannel)->getTable())->toBe('community_channels');
});

// ===========================================================================
// The tables physically build under the renamed name, and a row persists there
// ===========================================================================

it('builds the renamed panel schema and persists a post round-trip into community_*', function (): void {
    RenamesForumPanel::to('community');

    // The renamed conversational tables exist (built via PanelTablesBuilder, the exact
    // path the forum panel migration takes) and carry the canonical panel schema.
    expect(Schema::hasTable('community_channels'))->toBeTrue()
        ->and(Schema::hasTable('community_messages'))->toBeTrue()
        ->and(Schema::hasColumn('community_messages', 'panel'))->toBeTrue()
        ->and(Schema::hasColumns('community_messages', ['channel_id', 'sender_id', 'reply_to_id']))->toBeTrue();

    // A concrete forum channel + post persist into the community_* schema, proving the
    // models write where config points — real isolation under the rename, not a string.
    $channel = ForumChannel::query()->create([
        'type' => ForumServiceProvider::TYPE,
        'created_by' => 'd3d4e2cb-8e0c-ea66-8cc2-1379ac3a7686',
        'name' => 'Community topic',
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

    expect(ForumMessage::query()->getQuery()->from)->toBe('community_messages')
        ->and(ForumMessage::query()->whereKey($message->getKey())->exists())->toBeTrue()
        ->and((string) $channel->getAttribute('panel'))->toBe('community')
        // Isolation holds under the rename: nothing leaks into the default chatom_* tables.
        ->and(DefaultChannel::query()->count())->toBe(0)
        ->and(DefaultMessage::query()->count())->toBe(0);
});

// ===========================================================================
// Config is honestly the single source read at resolve time
// ===========================================================================

it('resolves the forum panel from the registry by whatever config names it', function (): void {
    RenamesForumPanel::to('community');

    expect(config('chatom-forum.panel'))->toBe('community')
        ->and(app(PanelRegistry::class)->get((string) config('chatom-forum.panel'))->getId())
        ->toBe('community');
});
