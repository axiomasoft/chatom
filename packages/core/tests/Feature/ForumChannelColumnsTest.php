<?php

declare(strict_types=1);

use Chatom\Channels\Internal\Http\Resources\ChannelResource;
use Chatom\Channels\Internal\Views\ChannelViewMapper;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Data\StorageSettings;
use Chatom\Spaces\Internal\ScopeResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * Pins the minimal core change the forum slice requires (Slice forum-0-scaffold,
 * criterion 2): the additive channels.title + channels.locked_at migration applies
 * cleanly on SQLite and both columns surface on the Channel model (write+read via
 * casts) AND on the ChannelResource. The columns are nullable and additive — an
 * ordinary channel created without them stays valid (visible/default behaviour
 * unchanged).
 */
uses(RefreshDatabase::class);

it('adds title and locked_at to the channels table', function (): void {
    $model = app(StorageSettings::class)->model('channel');
    $table = (new $model)->getTable();

    expect(Schema::hasColumns($table, ['title', 'locked_at']))->toBeTrue();
});

it('persists and reads title and locked_at through the Channel model', function (): void {
    $lockedAt = Carbon::parse('2026-06-30 12:00:00');

    $channel = Channel::query()->create([
        'type' => 'forum_topic',
        'created_by_type' => 'user', 'created_by_id' => 'd3d4e2cb-8e0c-ea66-8cc2-1379ac3a7686',
        'title' => 'Release planning',
        'locked_at' => $lockedAt,
    ]);

    $fresh = $channel->fresh();

    expect($fresh->title)->toBe('Release planning')
        // locked_at is cast to a Carbon datetime, not a raw string.
        ->and($fresh->locked_at)->toBeInstanceOf(Carbon::class)
        ->and($fresh->locked_at->equalTo($lockedAt))->toBeTrue();
});

it('leaves title and locked_at null on an ordinary channel', function (): void {
    $channel = Channel::query()->create([
        'type' => 'messaging',
        'created_by_type' => 'user', 'created_by_id' => 'd3d4e2cb-8e0c-ea66-8cc2-1379ac3a7686',
    ]);

    $fresh = $channel->fresh();

    expect($fresh->title)->toBeNull()
        ->and($fresh->locked_at)->toBeNull();
});

it('exposes title and locked_at on the ChannelResource', function (): void {
    $lockedAt = Carbon::parse('2026-06-30 12:00:00');

    $channel = Channel::query()->create([
        'type' => 'forum_topic',
        'created_by_type' => 'user', 'created_by_id' => 'd3d4e2cb-8e0c-ea66-8cc2-1379ac3a7686',
        'title' => 'Release planning',
        'locked_at' => $lockedAt,
    ]);

    $payload = (new ChannelResource(app(ChannelViewMapper::class)->map($channel, app(ScopeResolver::class)->spaceFromModel($channel))))->toArray(Request::create('/'));

    expect($payload)->toHaveKey('title')
        ->and($payload)->toHaveKey('locked_at')
        ->and($payload['title'])->toBe('Release planning')
        ->and($payload['locked_at'])->toBe($lockedAt->toIso8601String());
});

it('renders a null locked_at on an open channel resource', function (): void {
    $channel = Channel::query()->create([
        'type' => 'messaging',
        'created_by_type' => 'user', 'created_by_id' => 'd3d4e2cb-8e0c-ea66-8cc2-1379ac3a7686',
    ]);

    $payload = (new ChannelResource(app(ChannelViewMapper::class)->map($channel, app(ScopeResolver::class)->spaceFromModel($channel))))->toArray(Request::create('/'));

    expect($payload['title'])->toBeNull()
        ->and($payload['locked_at'])->toBeNull();
});
