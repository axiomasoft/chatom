<?php

declare(strict_types=1);

use Chatom\Channels\Models\Channel;
use Chatom\Forum\ForumServiceProvider;
use Chatom\Forum\Internal\Models\ForumChannel;
use Chatom\Forum\Internal\Models\ForumMessage;
use Chatom\Forum\Tests\Support\RenamesForumSpace;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Internal\SpaceRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

/**
 * Proves config('chatom-forum.space') is the REAL single source for the forum's own space name
 * — not a value read in some places and hardcoded to 'forum' in others. RenamesForumSpace
 * flips the config to a dedicated 'community' name, forgets the SpaceRegistry singleton so
 * the provider re-maps from config, and builds the renamed space's tables via the same
 * SchemaFixtures path the forum space migration uses. Every forum reference then
 * re-points to community_*; a hardcoded 'forum' anywhere would fail one of these.
 *
 * (Pest forbids binding a second concrete TestCase onto a Feature file, so the rename runs
 * in the test body atop the shared harness rather than via a per-file defineEnvironment.)
 */
uses(RefreshDatabase::class);

// ===========================================================================
// Provider id + table map follow config
// ===========================================================================

it('re-points the forum space provider id and table map to the config name', function (): void {
    $registry = RenamesForumSpace::to('community');

    expect($registry->has('community'))->toBeTrue()
        // The old default name is NOT registered — the rename re-points, not duplicates.
        ->and($registry->has('forum'))->toBeFalse();

    $space = $registry->get('community');

    expect($space->getId())->toBe('community')
        ->and($space->channelTypeKey())->toBe(ForumServiceProvider::TYPE)
        ->and($space->table('channels'))->toBe('chatom_community_channels')
        ->and($space->table('members'))->toBe('chatom_community_members')
        ->and($space->table('messages'))->toBe('chatom_community_messages')
        ->and($space->table('reactions'))->toBe('chatom_community_reactions')
        ->and($space->table('attachments'))->toBe('chatom_community_attachments')
        ->and($space->table('mentions'))->toBe('chatom_community_mentions');
});

// ===========================================================================
// The CONCRETE per-space models follow config (proving NOT a hardcoded 'forum')
// ===========================================================================

it('re-points the concrete per-space models getTable() to the config name', function (): void {
    // Before the rename the models resolve the default forum_* names.
    expect((new ForumMessage)->getTable())->toBe('chatom_forum_messages')
        ->and((new ForumChannel)->getTable())->toBe('chatom_forum_channels');

    RenamesForumSpace::to('community');

    // chatomSpaceName() reads config('chatom-forum.space'), so getTable() follows the rename —
    // a hardcoded 'forum' here would still resolve forum_messages and fail.
    expect((new ForumMessage)->getTable())->toBe('chatom_community_messages')
        ->and((new ForumChannel)->getTable())->toBe('chatom_community_channels');
});

// ===========================================================================
// The tables physically build under the renamed name, and a row persists there
// ===========================================================================

it('builds the renamed space schema and persists a post round-trip into community_*', function (): void {
    RenamesForumSpace::to('community');

    // The renamed conversational tables exist (built via SchemaFixtures, the exact
    // path the forum space migration takes) and carry the canonical space schema.
    expect(Schema::hasTable('chatom_community_channels'))->toBeTrue()
        ->and(Schema::hasTable('chatom_community_messages'))->toBeTrue()
        ->and(Schema::hasColumn('chatom_community_messages', 'space'))->toBeFalse()
        ->and(Schema::hasColumns('chatom_community_messages', ['channel_id', 'sender_id', 'reply_to_id']))->toBeTrue();

    // A concrete forum channel + post persist into the community_* schema, proving the
    // models write where config points — real isolation under the rename, not a string.
    $channel = ForumChannel::query()->create([
        'type' => ForumServiceProvider::TYPE,
        'created_by_type' => 'user', 'created_by_id' => 'd3d4e2cb-8e0c-ea66-8cc2-1379ac3a7686',
        'name' => 'Community topic',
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

    expect(ForumMessage::query()->getQuery()->from)->toBe('chatom_community_messages')
        ->and(ForumMessage::query()->whereKey($message->getKey())->exists())->toBeTrue()
        ->and((string) $channel->chatomSpaceId())->toBe('community')
        // Isolation holds under the rename: nothing leaks into the default chatom_* tables.
        ->and(Channel::query()->count())->toBe(0)
        ->and(Message::query()->count())->toBe(0);
});

// ===========================================================================
// Config is honestly the single source read at resolve time
// ===========================================================================

it('resolves the forum space from the registry by whatever config names it', function (): void {
    RenamesForumSpace::to('community');

    expect(config('chatom-forum.space'))->toBe('community')
        ->and(app(SpaceRegistry::class)->get((string) config('chatom-forum.space'))->getId())
        ->toBe('community');
});
