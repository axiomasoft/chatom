<?php

declare(strict_types=1);

use Chatom\Schema\Internal\Data\ExpectedSchema;
use Chatom\Schema\Internal\Data\SchemaFinding;
use Chatom\Schema\Internal\Services\SchemaComparator;

function pinsExpected(): ExpectedSchema
{
    $expected = new ExpectedSchema;
    $expected->tables['chatom_pins'] = [
        'columns' => ['id' => ['type' => 'uuid', 'nullable' => false], 'channel_id' => ['type' => 'uuid', 'nullable' => false], 'pinned_at' => ['type' => 'dateTime', 'nullable' => false], 'note' => ['type' => 'geometry', 'nullable' => true]],
        'primary' => ['id'],
        'indexes' => ['chatom_pins_channel_message_unique' => ['columns' => ['channel_id', 'message_id'], 'unique' => true], 'chatom_pins_message_id_idx' => ['columns' => ['message_id'], 'unique' => false]],
        'foreign' => ['chatom_pins_channel_id_fk' => ['columns' => ['channel_id'], 'on' => 'chatom_channels', 'references' => ['id'], 'on_delete' => 'cascade', 'on_update' => 'no action', 'definition' => ['name' => 'foreign', 'columns' => ['channel_id'], 'references' => ['id'], 'on' => 'chatom_channels', 'onDelete' => 'cascade']]],
        'objects' => ['chatom_pins_state_check' => ['kind' => 'check', 'definition' => 'score >= 0']],
    ];
    $expected->tables['chatom_mentions'] = ['columns' => [], 'primary' => [], 'indexes' => [], 'foreign' => [], 'objects' => []];

    return $expected;
}

function pinsActual(): array
{
    return ['chatom_pins' => [
        'columns' => [
            ['name' => 'id', 'type_name' => 'uuid', 'type' => 'uuid', 'nullable' => false],
            ['name' => 'channel_id', 'type_name' => 'varchar', 'type' => 'varchar(64)', 'nullable' => true],
            ['name' => 'pinned_at', 'type_name' => 'timestamp', 'type' => 'timestamp without time zone', 'nullable' => false],
            ['name' => 'note', 'type_name' => 'geometry', 'type' => 'geometry', 'nullable' => true],
            ['name' => 'legacy', 'type_name' => 'text', 'type' => 'text', 'nullable' => true],
        ],
        'indexes' => [
            ['name' => 'chatom_pins_pkey', 'columns' => ['id'], 'unique' => true, 'primary' => true],
            ['name' => 'chatom_pins_channel_message_unique', 'columns' => ['message_id', 'channel_id'], 'unique' => true, 'primary' => false],
            ['name' => 'chatom_pins_channel_id_index', 'columns' => ['channel_id'], 'unique' => false, 'primary' => false],
        ],
        'foreign_keys' => [['name' => 'chatom_pins_channel_id_fk', 'columns' => ['channel_id'], 'foreign_table' => 'chatom_channels', 'foreign_columns' => ['id'], 'on_delete' => 'set null', 'on_update' => 'cascade', 'definition_verified' => true]],
        'objects' => ['chatom_pins_old_check' => ['kind' => 'check', 'definition' => 'score >= 0', 'enforced' => true]],
    ]];
}

it('reports every drift between the expected and the actual pgsql schema', function (): void {
    $lines = array_map(
        static fn (SchemaFinding $finding): string => $finding->line(),
        (new SchemaComparator)->compare(pinsExpected(), pinsActual(), 'pgsql', ['chatom_pins', 'chatom_scratch']),
    );
    $kinds = array_values(array_unique(array_map(static fn (string $line): string => explode(' ', $line)[0], $lines)));

    expect($lines)->toContain('column-definition-unverified chatom_pins.note')
        ->toContain('column-nullable chatom_pins.channel_id expected [not null] actual [null]')
        ->toContain('column-type chatom_pins.channel_id expected [uuid] actual [varchar(64)]')
        ->toContain('index-shape chatom_pins.chatom_pins_channel_message_unique expected [unique (channel_id,message_id) btree] actual [unique (message_id,channel_id) unknown method]')
        ->toContain('missing-index chatom_pins.chatom_pins_message_id_idx')
        ->toContain('missing-object chatom_pins.chatom_pins_state_check expected [check] actual []')
        ->toContain('missing-table chatom_mentions.*')
        ->toContain('unexpected-column chatom_pins.legacy')
        ->toContain('unexpected-index chatom_pins.chatom_pins_channel_id_index expected [] actual [(channel_id) unknown method]')
        ->toContain('unexpected-object chatom_pins.chatom_pins_old_check expected [] actual [check]')
        ->toContain('unexpected-table chatom_scratch.*')
        ->and($kinds)->toContain('foreign-key-shape');
});

it('keeps an unknown index method unverified without inventing a shape difference', function (): void {
    $expected = pinsExpected();
    $name = 'chatom_pins_channel_message_unique';
    $expected->tables['chatom_pins']['index_definitions'][$name] = ['name' => 'unique', 'index' => $name, 'columns' => ['channel_id', 'message_id']];
    $actual = pinsActual();
    $actual['chatom_pins']['indexes'][1]['columns'] = ['channel_id', 'message_id'];
    $actual['chatom_pins']['indexes'][1]['definition_verified'] = true;
    $findings = array_values(array_filter(
        (new SchemaComparator)->compare($expected, $actual, 'sqlite'),
        static fn (SchemaFinding $finding): bool => $finding->subject === $name,
    ));

    expect(array_map(static fn (SchemaFinding $finding): string => $finding->kind, $findings))->toBe(['index-definition-unverified']);
});

it('refuses unsupported primary-key algorithms even with a matching catalog key', function (): void {
    $expected = pinsExpected();
    $definition = ['name' => 'primary', 'index' => 'primary', 'columns' => ['id'], 'algorithm' => 'gin'];
    $expected->tables['chatom_pins']['primary_definition'] = $definition;
    $expected->tables['chatom_pins']['index_definitions']['primary'] = $definition;
    $actual = pinsActual();
    $actual['chatom_pins']['indexes'][0]['definition_verified'] = true;
    $actual['chatom_pins']['indexes'][0]['algorithm'] = 'btree';
    $findings = array_values(array_filter(
        (new SchemaComparator)->compare($expected, $actual, 'pgsql'),
        static fn (SchemaFinding $finding): bool => $finding->subject === 'primary',
    ));

    expect(array_map(static fn (SchemaFinding $finding): string => $finding->kind, $findings))->toBe(['index-definition-unverified']);
});

it('matches SQLite foreign keys by signature and leaves deferrability unverified', function (): void {
    $actual = pinsActual();
    $actual['chatom_pins']['foreign_keys'][0]['name'] = null;
    $actual['chatom_pins']['foreign_keys'][0]['definition_verified'] = false;
    $actual['chatom_pins']['foreign_keys'][0]['on_delete'] = 'cascade';

    $foreign = array_values(array_filter(
        array_map(static fn (SchemaFinding $finding): string => $finding->line(), (new SchemaComparator)->compare(pinsExpected(), $actual, 'sqlite')),
        static fn (string $line): bool => str_contains($line, 'foreign-key'),
    ));

    expect($foreign)->toBe(['foreign-key-definition-unverified chatom_pins.chatom_pins_channel_id_fk']);
});
