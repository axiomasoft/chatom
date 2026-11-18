<?php

declare(strict_types=1);

use Chatom\Schema\Internal\Data\ExpectedSchema;
use Chatom\Schema\Internal\Services\SchemaInspector;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Builder;

it('bounds catalog proof to supported PostgreSQL versions and verified metadata', function (mixed $truth, mixed $false, string $version, bool $supported): void {
    $connection = Mockery::mock(Connection::class);
    $schema = Mockery::mock(Builder::class);
    $connection->shouldReceive('getSchemaBuilder')->andReturn($schema);
    $connection->shouldReceive('getTablePrefix')->andReturn('');
    $connection->shouldReceive('getDriverName')->andReturn('pgsql');
    $connection->shouldReceive('getServerVersion')->andReturn($version);
    $schema->shouldReceive('getColumns')->with('sample')->andReturn([]);
    $schema->shouldReceive('getIndexes')->with('sample')->andReturn([
        ['name' => 'ordinary', 'columns' => ['id'], 'unique' => true, 'primary' => true],
        ['name' => 'unverified', 'columns' => ['id'], 'unique' => false, 'primary' => false],
    ]);
    $schema->shouldReceive('getForeignKeys')->with('sample')->andReturn([]);
    $connection->shouldReceive('select')->andReturnUsing(static function (string $sql) use ($truth, $false): array {
        if (str_contains($sql, 'from pg_index')) {
            return [(object) ['name' => 'ordinary', 'algorithm' => 'btree', 'verified' => $truth],
                (object) ['name' => 'unverified', 'algorithm' => 'btree', 'verified' => $false]];
        }

        return [];
    });
    $connection->shouldReceive('selectOne')->with('select current_schema() as name', [])->andReturn((object) ['name' => 'public']);
    $actual = (new SchemaInspector)->actual($connection, ['sample'], new ExpectedSchema);

    expect($actual['sample']['indexes'][0]['definition_verified'])->toBe($supported)
        ->and($actual['sample']['indexes'][1]['definition_verified'])->toBeFalse();
})->with([
    'native' => [true, false],
    'text protocol' => ['t', 'f'],
    'numeric strings' => ['1', '0'],
])->with([
    'PostgreSQL 16' => ['16.4', true],
    'PostgreSQL 17' => ['17.7', true],
    'PostgreSQL 18' => ['18.7', true],
    'older unverified catalog' => ['15.9', false],
    'future unverified catalog' => ['19.0', false],
]);
