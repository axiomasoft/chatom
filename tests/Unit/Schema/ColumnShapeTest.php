<?php

declare(strict_types=1);

use Chatom\Schema\Internal\Services\ColumnShape;

it('maps length, precision, scale and unsigned into the physical type', function (string $driver, array $column, ?string $sql): void {
    expect(ColumnShape::expected($driver, $column))->toBe($sql);
})->with([
    'pgsql string default length' => ['pgsql', ['type' => 'string'], 'varchar(255)'],
    'pgsql string length' => ['pgsql', ['type' => 'string', 'length' => 64], 'varchar(64)'],
    'pgsql char' => ['pgsql', ['type' => 'char', 'length' => 26], 'char(26)'],
    'pgsql uuid' => ['pgsql', ['type' => 'uuid'], 'uuid'],
    'mysql uuid' => ['mysql', ['type' => 'uuid'], 'char(36)'],
    'pgsql decimal' => ['pgsql', ['type' => 'decimal', 'total' => 10, 'places' => 4], 'numeric(10,4)'],
    'mysql decimal default' => ['mysql', ['type' => 'decimal'], 'decimal(8,2)'],
    'mysql unsigned decimal' => ['mysql', ['type' => 'decimal', 'total' => 8, 'places' => 2, 'unsigned' => true], 'decimal(8,2) unsigned'],
    'mysql unsupported unsigned text' => ['mysql', ['type' => 'text', 'unsigned' => true], null],
    'pgsql timestamp default precision' => ['pgsql', ['type' => 'dateTime'], 'timestamp without time zone'],
    'pgsql backend default precision six' => ['pgsql', ['type' => 'dateTime', 'precision' => 6], 'timestamp without time zone'],
    'pgsql zero precision' => ['pgsql', ['type' => 'dateTime', 'precision' => 0], 'timestamp(0) without time zone'],
    'pgsql timestamp precision' => ['pgsql', ['type' => 'timestampTz', 'precision' => 3], 'timestamp(3) with time zone'],
    'mysql datetime precision' => ['mysql', ['type' => 'dateTime', 'precision' => 3], 'datetime(3)'],
    'mysql unsigned int' => ['mysql', ['type' => 'integer', 'unsigned' => true], 'int unsigned'],
    'mysql tinyint' => ['mysql', ['type' => 'tinyInteger'], 'tinyint'],
    'pgsql bigint' => ['pgsql', ['type' => 'bigInteger'], 'bigint'],
    'unknown type' => ['pgsql', ['type' => 'geometry'], null],
    'sqlite does not attest varchar length' => ['sqlite', ['type' => 'string', 'length' => 64], null],
]);

it('normalises the reported physical type', function (): void {
    expect(ColumnShape::actual('pgsql', ['type' => 'Character Varying(64)']))->toBe('varchar(64)')
        ->and(ColumnShape::actual('pgsql', ['type' => 'character(26)']))->toBe('char(26)')
        ->and(ColumnShape::actual('mysql', ['type' => ' INT UNSIGNED ']))->toBe('int unsigned')
        ->and(ColumnShape::actual('pgsql', []))->toBeNull();
});

it('lists column attributes the repair proof does not cover', function (): void {
    expect(ColumnShape::unsupported(['name' => 'a', 'type' => 'string', 'nullable' => true, 'virtualAs' => 'x', 'generatedAs' => 'y']))
        ->toBe(['virtualAs' => 'x', 'generatedAs' => 'y'])
        ->and(ColumnShape::unsupported(['name' => 'a', 'type' => 'string', 'default' => 'x', 'comment' => 'c']))->toBe([]);
});
