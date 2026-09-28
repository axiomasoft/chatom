<?php

declare(strict_types=1);

use Chatom\Spaces\Space;

/*
|--------------------------------------------------------------------------
| Space — driver override accessors (Pc)
|--------------------------------------------------------------------------
|
| Pure VO round-trips for the per-space infrastructure-driver override
| (space-override ?? global). driver()/drivers() write the map; driverOverride()
| reads a kind back, returning null when the space keeps the configured default.
| No DB, no container — exercised exactly like the rest of SpacesTest.
*/

it('returns the same instance from driver()/drivers()/channelTypes()', function (string $method, array $args): void {
    $space = new Space;

    expect($space->{$method}(...$args))->toBe($space);
})->with([
    'driver' => ['driver', ['broadcast', 'spy']],
    'drivers' => ['drivers', [['broadcast' => 'spy']]],
    'channelTypes' => ['channelTypes', [['messaging']]],
]);

it('round-trips a single broadcast driver override through driverOverride()', function (): void {
    $space = (new Space)->driver('broadcast', 'spy');

    expect($space->driverOverride('broadcast'))->toBe('spy');
});

it('round-trips a single push driver override through driverOverride()', function (): void {
    $space = (new Space)->driver('push', 'fcm');

    expect($space->driverOverride('push'))->toBe('fcm');
});

it('returns null for a driver kind the space does not override', function (): void {
    // An unset override is the space-override ?? global no-op: the ChatManager
    // then falls through to chatom.drivers.{kind}.
    $space = new Space;

    expect($space->driverOverride('broadcast'))->toBeNull()
        ->and($space->driverOverride('push'))->toBeNull()
        ->and($space->driverOverride('search'))->toBeNull();
});

it('returns null for an unset kind even when another kind is overridden', function (): void {
    $space = (new Space)->driver('broadcast', 'spy');

    expect($space->driverOverride('broadcast'))->toBe('spy')
        ->and($space->driverOverride('push'))->toBeNull();
});

it('sets multiple driver overrides at once via drivers()', function (): void {
    $space = (new Space)->drivers(['broadcast' => 'spy', 'push' => 'fcm']);

    expect($space->driverOverride('broadcast'))->toBe('spy')
        ->and($space->driverOverride('push'))->toBe('fcm');
});

it('merges drivers() on top of the existing driver map without dropping prior kinds', function (): void {
    // drivers() spreads onto the existing map, so an earlier driver() entry for a
    // different kind survives.
    $space = (new Space)
        ->driver('broadcast', 'spy')
        ->drivers(['push' => 'fcm']);

    expect($space->driverOverride('broadcast'))->toBe('spy')
        ->and($space->driverOverride('push'))->toBe('fcm');
});

it('lets a later drivers() entry override the same kind set earlier', function (): void {
    $space = (new Space)
        ->driver('broadcast', 'spy')
        ->drivers(['broadcast' => 'redis']);

    expect($space->driverOverride('broadcast'))->toBe('redis');
});

it('lets a later driver() call override the same kind set earlier', function (): void {
    $space = (new Space)
        ->driver('broadcast', 'spy')
        ->driver('broadcast', 'echo');

    expect($space->driverOverride('broadcast'))->toBe('echo');
});

/*
|--------------------------------------------------------------------------
| Space — allowed channel types accessor (Pc)
|--------------------------------------------------------------------------
|
| allowedChannelTypes() returns the restricted key list or null (= every type
| allowed); channelTypes() writes it. null is the space-override ?? global no-op
| that ChannelService::create() reads to skip the scope guard entirely.
*/

it('returns null for allowedChannelTypes() when the space sets no scope', function (): void {
    expect((new Space)->allowedChannelTypes())->toBeNull();
});

it('round-trips a channel-type scope through allowedChannelTypes()', function (): void {
    $space = (new Space)->channelTypes(['messaging', 'team']);

    expect($space->allowedChannelTypes())->toBe(['messaging', 'team']);
});

it('keeps an empty channel-type scope as an empty list, not null', function (): void {
    // An empty list is a deliberate "allow nothing" scope and must stay distinct
    // from the unset (null = allow all) state.
    $space = (new Space)->channelTypes([]);

    expect($space->allowedChannelTypes())->toBe([])
        ->and($space->allowedChannelTypes())->not->toBeNull();
});

it('replaces the channel-type scope on a second channelTypes() call', function (): void {
    $space = (new Space)
        ->channelTypes(['messaging'])
        ->channelTypes(['team']);

    expect($space->allowedChannelTypes())->toBe(['team']);
});
