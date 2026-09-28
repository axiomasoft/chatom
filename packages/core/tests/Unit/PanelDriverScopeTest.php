<?php

declare(strict_types=1);

use Chatom\Spaces\Panel;

/*
|--------------------------------------------------------------------------
| Panel — driver override accessors (Pc)
|--------------------------------------------------------------------------
|
| Pure VO round-trips for the per-panel infrastructure-driver override
| (panel-override ?? global). driver()/drivers() write the map; driverOverride()
| reads a kind back, returning null when the panel keeps the configured default.
| No DB, no container — exercised exactly like the rest of PanelsTest.
*/

it('returns the same instance from driver()/drivers()/channelTypes()', function (string $method, array $args): void {
    $panel = new Panel;

    expect($panel->{$method}(...$args))->toBe($panel);
})->with([
    'driver' => ['driver', ['broadcast', 'spy']],
    'drivers' => ['drivers', [['broadcast' => 'spy']]],
    'channelTypes' => ['channelTypes', [['messaging']]],
]);

it('round-trips a single broadcast driver override through driverOverride()', function (): void {
    $panel = (new Panel)->driver('broadcast', 'spy');

    expect($panel->driverOverride('broadcast'))->toBe('spy');
});

it('round-trips a single push driver override through driverOverride()', function (): void {
    $panel = (new Panel)->driver('push', 'fcm');

    expect($panel->driverOverride('push'))->toBe('fcm');
});

it('returns null for a driver kind the panel does not override', function (): void {
    // An unset override is the panel-override ?? global no-op: the ChatManager
    // then falls through to chatom.drivers.{kind}.
    $panel = new Panel;

    expect($panel->driverOverride('broadcast'))->toBeNull()
        ->and($panel->driverOverride('push'))->toBeNull()
        ->and($panel->driverOverride('search'))->toBeNull();
});

it('returns null for an unset kind even when another kind is overridden', function (): void {
    $panel = (new Panel)->driver('broadcast', 'spy');

    expect($panel->driverOverride('broadcast'))->toBe('spy')
        ->and($panel->driverOverride('push'))->toBeNull();
});

it('sets multiple driver overrides at once via drivers()', function (): void {
    $panel = (new Panel)->drivers(['broadcast' => 'spy', 'push' => 'fcm']);

    expect($panel->driverOverride('broadcast'))->toBe('spy')
        ->and($panel->driverOverride('push'))->toBe('fcm');
});

it('merges drivers() on top of the existing driver map without dropping prior kinds', function (): void {
    // drivers() spreads onto the existing map, so an earlier driver() entry for a
    // different kind survives.
    $panel = (new Panel)
        ->driver('broadcast', 'spy')
        ->drivers(['push' => 'fcm']);

    expect($panel->driverOverride('broadcast'))->toBe('spy')
        ->and($panel->driverOverride('push'))->toBe('fcm');
});

it('lets a later drivers() entry override the same kind set earlier', function (): void {
    $panel = (new Panel)
        ->driver('broadcast', 'spy')
        ->drivers(['broadcast' => 'redis']);

    expect($panel->driverOverride('broadcast'))->toBe('redis');
});

it('lets a later driver() call override the same kind set earlier', function (): void {
    $panel = (new Panel)
        ->driver('broadcast', 'spy')
        ->driver('broadcast', 'echo');

    expect($panel->driverOverride('broadcast'))->toBe('echo');
});

/*
|--------------------------------------------------------------------------
| Panel — allowed channel types accessor (Pc)
|--------------------------------------------------------------------------
|
| allowedChannelTypes() returns the restricted key list or null (= every type
| allowed); channelTypes() writes it. null is the panel-override ?? global no-op
| that ChannelService::create() reads to skip the scope guard entirely.
*/

it('returns null for allowedChannelTypes() when the panel sets no scope', function (): void {
    expect((new Panel)->allowedChannelTypes())->toBeNull();
});

it('round-trips a channel-type scope through allowedChannelTypes()', function (): void {
    $panel = (new Panel)->channelTypes(['messaging', 'team']);

    expect($panel->allowedChannelTypes())->toBe(['messaging', 'team']);
});

it('keeps an empty channel-type scope as an empty list, not null', function (): void {
    // An empty list is a deliberate "allow nothing" scope and must stay distinct
    // from the unset (null = allow all) state.
    $panel = (new Panel)->channelTypes([]);

    expect($panel->allowedChannelTypes())->toBe([])
        ->and($panel->allowedChannelTypes())->not->toBeNull();
});

it('replaces the channel-type scope on a second channelTypes() call', function (): void {
    $panel = (new Panel)
        ->channelTypes(['messaging'])
        ->channelTypes(['team']);

    expect($panel->allowedChannelTypes())->toBe(['team']);
});
