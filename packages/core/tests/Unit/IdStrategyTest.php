<?php

declare(strict_types=1);

use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Schema\Contracts\IdStrategy;
use Chatom\Schema\IdStrategyResolver;
use Chatom\Schema\Internal\AutoIncrementIds;
use Chatom\Schema\Internal\UlidIds;
use Chatom\Schema\Internal\Uuid7Ids;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Concerns\HasUuids;

it('implements the IdStrategy contract for every strategy', function (IdStrategy $strategy): void {
    expect($strategy)->toBeInstanceOf(IdStrategy::class);
})->with([
    'uuid7' => fn (): IdStrategy => new Uuid7Ids,
    'ulid' => fn (): IdStrategy => new UlidIds,
    'bigint' => fn (): IdStrategy => new AutoIncrementIds,
]);

it('casts Uuid7Ids and UlidIds keys to string', function (IdStrategy $strategy): void {
    expect($strategy->cast())->toBe('string');
})->with([
    'uuid7' => fn (): IdStrategy => new Uuid7Ids,
    'ulid' => fn (): IdStrategy => new UlidIds,
]);

it('casts AutoIncrementIds keys to integer', function (): void {
    expect((new AutoIncrementIds)->cast())->toBe('integer');
});

it('maps Uuid7Ids to the HasUuids model concern', function (): void {
    expect((new Uuid7Ids)->modelConcern())->toBe(HasUuids::class);
});

it('maps UlidIds to the HasUlids model concern', function (): void {
    expect((new UlidIds)->modelConcern())->toBe(HasUlids::class);
});

it('exposes no model concern for AutoIncrementIds', function (): void {
    expect((new AutoIncrementIds)->modelConcern())->toBeNull();
});

it('resolves the default strategy from config when no key is given', function (): void {
    expect(config('chatom.ids.default'))->toBe('uuid7')
        ->and(app(IdStrategyResolver::class)->resolve())->toBeInstanceOf(Uuid7Ids::class);
});

it('resolves a strategy by its config key', function (string $key, string $expected): void {
    expect(app(IdStrategyResolver::class)->resolve($key))->toBeInstanceOf($expected);
})->with([
    'uuid7' => ['uuid7', Uuid7Ids::class],
    'ulid' => ['ulid', UlidIds::class],
    'bigint' => ['bigint', AutoIncrementIds::class],
]);

it('honours a non-default config default when resolving without a key', function (): void {
    ChatomConfig::set('chatom.ids.default', 'bigint');

    expect(app(IdStrategyResolver::class)->resolve())->toBeInstanceOf(AutoIncrementIds::class);
});

it('throws on an unknown strategy key', function (): void {
    app(IdStrategyResolver::class)->resolve('b6957d04-6266-83da-3854-974e02e35fdd');
})->throws(InvalidArgumentException::class);
