<?php

declare(strict_types=1);

use Carbon\CarbonInterface;
use Chatom\Presence\Internal\Drivers\CachePresenceStore;
use Chatom\Realtime\Internal\Drivers\ArrayPresenceStore;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Carbon;

afterEach(function (): void {
    Carbon::setTestNow();
});

/*
|--------------------------------------------------------------------------
| ArrayPresenceStore
|--------------------------------------------------------------------------
*/

it('touches a key and reports it as present', function (): void {
    $store = new ArrayPresenceStore;

    $store->touch('presence:ch-1:u-1', 30);

    expect($store->exists('presence:ch-1:u-1'))->toBeTrue();
});

it('reports an untouched key as absent', function (): void {
    expect((new ArrayPresenceStore)->exists('presence:ch-1:u-1'))->toBeFalse();
});

it('expires a key past its TTL on the array store', function (): void {
    Carbon::setTestNow('2026-06-29 12:00:00');

    $store = new ArrayPresenceStore;
    $store->touch('presence:ch-1:u-1', 5);

    expect($store->exists('presence:ch-1:u-1'))->toBeTrue();

    Carbon::setTestNow(Carbon::now()->addSeconds(6));

    expect($store->exists('presence:ch-1:u-1'))->toBeFalse();
});

it('keeps a key alive until exactly its TTL boundary on the array store', function (): void {
    Carbon::setTestNow('2026-06-29 12:00:00');

    $store = new ArrayPresenceStore;
    $store->touch('presence:ch-1:u-1', 5);

    Carbon::setTestNow(Carbon::now()->addSeconds(4));

    expect($store->exists('presence:ch-1:u-1'))->toBeTrue();
});

it('forgets a key on the array store', function (): void {
    $store = new ArrayPresenceStore;
    $store->touch('presence:ch-1:u-1', 30);

    $store->forget('presence:ch-1:u-1');

    expect($store->exists('presence:ch-1:u-1'))->toBeFalse();
});

it('selects live keys by pattern on the array store', function (): void {
    $store = new ArrayPresenceStore;
    $store->touch('presence:ch-1:u-1', 30);
    $store->touch('presence:ch-1:u-2', 30);
    $store->touch('presence:ch-2:u-1', 30);

    $matched = $store->keys('presence:ch-1:*');

    sort($matched);

    expect($matched)->toBe(['presence:ch-1:u-1', 'presence:ch-1:u-2']);
});

it('omits expired keys from a pattern match on the array store', function (): void {
    Carbon::setTestNow('2026-06-29 12:00:00');

    $store = new ArrayPresenceStore;
    $store->touch('presence:ch-1:u-1', 30);
    $store->touch('presence:ch-1:u-2', 5);

    Carbon::setTestNow(Carbon::now()->addSeconds(6));

    expect($store->keys('presence:ch-1:*'))->toBe(['presence:ch-1:u-1']);
});

it('returns the touch timestamp as a CarbonInterface on the array store', function (): void {
    Carbon::setTestNow('2026-06-29 12:00:00');

    $store = new ArrayPresenceStore;
    $store->touch('presence:ch-1:u-1', 30);

    $touchedAt = $store->lastTouchedAt('presence:ch-1:u-1');

    expect($touchedAt)->toBeInstanceOf(CarbonInterface::class)
        ->and($touchedAt->getTimestamp())->toBe(Carbon::now()->getTimestamp());
});

it('returns null lastTouchedAt for an absent key on the array store', function (): void {
    expect((new ArrayPresenceStore)->lastTouchedAt('presence:ch-1:u-1'))->toBeNull();
});

it('returns null lastTouchedAt for an expired key on the array store', function (): void {
    Carbon::setTestNow('2026-06-29 12:00:00');

    $store = new ArrayPresenceStore;
    $store->touch('presence:ch-1:u-1', 5);

    Carbon::setTestNow(Carbon::now()->addSeconds(6));

    expect($store->lastTouchedAt('presence:ch-1:u-1'))->toBeNull();
});

/*
|--------------------------------------------------------------------------
| CachePresenceStore (array-cache backed)
|--------------------------------------------------------------------------
*/

function makeCachePresenceStore(): CachePresenceStore
{
    /** @var Repository $cache */
    $cache = app('cache')->store('array');

    return new CachePresenceStore(cache: $cache);
}

it('touches a key and reports it as present on the cache store', function (): void {
    $store = makeCachePresenceStore();

    $store->touch('presence:ch-1:u-1', 30);

    expect($store->exists('presence:ch-1:u-1'))->toBeTrue();
});

it('reports an untouched key as absent on the cache store', function (): void {
    expect(makeCachePresenceStore()->exists('presence:ch-1:u-1'))->toBeFalse();
});

it('forgets a key on the cache store', function (): void {
    $store = makeCachePresenceStore();
    $store->touch('presence:ch-1:u-1', 30);

    $store->forget('presence:ch-1:u-1');

    expect($store->exists('presence:ch-1:u-1'))->toBeFalse();
});

it('returns the touch timestamp as a CarbonInterface on the cache store', function (): void {
    Carbon::setTestNow('2026-06-29 12:00:00');

    $store = makeCachePresenceStore();
    $store->touch('presence:ch-1:u-1', 30);

    $touchedAt = $store->lastTouchedAt('presence:ch-1:u-1');

    expect($touchedAt)->toBeInstanceOf(CarbonInterface::class)
        ->and($touchedAt->getTimestamp())->toBe(Carbon::now()->getTimestamp());
});

it('returns null lastTouchedAt for an absent key on the cache store', function (): void {
    expect(makeCachePresenceStore()->lastTouchedAt('presence:ch-1:u-1'))->toBeNull();
});

it('selects live keys by pattern through the index on the cache store', function (): void {
    $store = makeCachePresenceStore();
    $store->touch('presence:ch-1:u-1', 30);
    $store->touch('presence:ch-1:u-2', 30);
    $store->touch('presence:ch-2:u-1', 30);

    $matched = $store->keys('presence:ch-1:*');

    sort($matched);

    expect($matched)->toBe(['presence:ch-1:u-1', 'presence:ch-1:u-2']);
});

it('drops forgotten keys from the index on the cache store', function (): void {
    $store = makeCachePresenceStore();
    $store->touch('presence:ch-1:u-1', 30);
    $store->touch('presence:ch-1:u-2', 30);

    $store->forget('presence:ch-1:u-1');

    expect($store->keys('presence:ch-1:*'))->toBe(['presence:ch-1:u-2']);
});

it('expires a key past its TTL on the cache store', function (): void {
    Carbon::setTestNow('2026-06-29 12:00:00');

    $store = makeCachePresenceStore();
    $store->touch('presence:ch-1:u-1', 5);

    expect($store->exists('presence:ch-1:u-1'))->toBeTrue();

    Carbon::setTestNow(Carbon::now()->addSeconds(6));

    expect($store->exists('presence:ch-1:u-1'))->toBeFalse();
});

it('prunes store-expired members from the index on the cache store', function (): void {
    Carbon::setTestNow('2026-06-29 12:00:00');

    $store = makeCachePresenceStore();
    $store->touch('presence:ch-1:u-1', 30);
    $store->touch('presence:ch-1:u-2', 5);

    Carbon::setTestNow(Carbon::now()->addSeconds(6));

    expect($store->keys('presence:ch-1:*'))->toBe(['presence:ch-1:u-1']);
});
