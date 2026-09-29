<?php

declare(strict_types=1);

use Chatom\Schema\Contracts\IdStrategy;
use Chatom\Schema\Internal\AutoIncrementIds;
use Chatom\Schema\Internal\UlidIds;
use Chatom\Schema\Internal\Uuid7Ids;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Each strategy drives a real SQLite (in-memory) Schema build through a
 * dedicated probe table, so collisions are impossible under random ordering.
 * Probe tables are dropped after every test to keep the schema clean.
 */
$probeTables = [
    'uuid7' => 'chatom_id_probe_uuid7',
    'ulid' => 'chatom_id_probe_ulid',
    'bigint' => 'chatom_id_probe_bigint',
];

afterEach(function () use ($probeTables): void {
    foreach ($probeTables as $table) {
        Schema::dropIfExists($table);
    }
});

it('creates the primary-key column via key()', function (IdStrategy $strategy, string $table): void {
    Schema::create($table, function (Blueprint $blueprint) use ($strategy): void {
        $strategy->key($blueprint);
    });

    expect(Schema::hasTable($table))->toBeTrue()
        ->and(Schema::hasColumn($table, 'id'))->toBeTrue();
})->with([
    'uuid7' => [fn (): IdStrategy => new Uuid7Ids, 'chatom_id_probe_uuid7'],
    'ulid' => [fn (): IdStrategy => new UlidIds, 'chatom_id_probe_ulid'],
    'bigint' => [fn (): IdStrategy => new AutoIncrementIds, 'chatom_id_probe_bigint'],
]);

it('honours a custom primary-key column name', function (IdStrategy $strategy, string $table): void {
    Schema::create($table, function (Blueprint $blueprint) use ($strategy): void {
        $strategy->key($blueprint, 'channel_id');
    });

    expect(Schema::hasColumn($table, 'channel_id'))->toBeTrue();
})->with([
    'uuid7' => [fn (): IdStrategy => new Uuid7Ids, 'chatom_id_probe_uuid7'],
    'ulid' => [fn (): IdStrategy => new UlidIds, 'chatom_id_probe_ulid'],
    'bigint' => [fn (): IdStrategy => new AutoIncrementIds, 'chatom_id_probe_bigint'],
]);

it('adds a nullable reference column via reference()', function (IdStrategy $strategy, string $table): void {
    Schema::create($table, function (Blueprint $blueprint) use ($strategy): void {
        $strategy->key($blueprint);
        $strategy->reference($blueprint, 'channel_id', nullable: true);
    });

    expect(Schema::hasColumn($table, 'channel_id'))->toBeTrue();
})->with([
    'uuid7' => [fn (): IdStrategy => new Uuid7Ids, 'chatom_id_probe_uuid7'],
    'ulid' => [fn (): IdStrategy => new UlidIds, 'chatom_id_probe_ulid'],
    'bigint' => [fn (): IdStrategy => new AutoIncrementIds, 'chatom_id_probe_bigint'],
]);

it('adds a nullable actor column via actor()', function (IdStrategy $strategy, string $table): void {
    Schema::create($table, function (Blueprint $blueprint) use ($strategy): void {
        $strategy->key($blueprint);
        $strategy->actor($blueprint, 'created_by', nullable: true);
    });

    expect(Schema::hasColumn($table, 'created_by'))->toBeTrue();
})->with([
    'uuid7' => [fn (): IdStrategy => new Uuid7Ids, 'chatom_id_probe_uuid7'],
    'ulid' => [fn (): IdStrategy => new UlidIds, 'chatom_id_probe_ulid'],
    'bigint' => [fn (): IdStrategy => new AutoIncrementIds, 'chatom_id_probe_bigint'],
]);
