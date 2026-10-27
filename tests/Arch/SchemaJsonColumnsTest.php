<?php

declare(strict_types=1);

use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Enums\IdStrategy;
use Chatom\Schema\Internal\Data\ExpectedSchema;
use Chatom\Schema\Internal\Services\RecordingSchemaWriter;
use Chatom\Schema\Internal\Services\SchemaStepRunner;
use Chatom\Schema\Internal\Services\SpaceSchemaFactory;
use Chatom\Tests\Arch\Fixtures\SchemaJson\StatusJsonStep;
use Chatom\Tests\Support\Schema\SchemaDdl;
use Chatom\Tests\TestCase;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/fixtures/schema-json/StatusJsonStep.php';

uses(TestCase::class);

/**
 * JSON columns are opaque application data: never an order, filter, unique, authorization or retention key. Every
 * entry needs a reason; the allowlist changes only together with that reason in docs/reference/data-model.md.
 */
const SCHEMA_JSON_ALLOWLIST = [
    'channels.settings' => 'opaque application data',
    'channels.extra_data' => 'opaque application data',
    'messages.extra_data' => 'opaque application data',
    'messages.content' => 'document read as a whole',
    'messages.reaction_summary' => 'projection read as a whole',
    'attachments.meta' => 'metadata read as a whole',
    'polls.data' => 'node state read as a whole',
    'outbox.payload' => 'event body',
    'outbox_deliveries.payload' => 'immutable versioned delivery input read as a whole',
    'outbox_deliveries.scope' => 'captured semantic delivery scope read as a whole',
    'outbox_deliveries.progress' => 'internal fanout checkpoint read as a whole under lease CAS',
    'agent_reply_slots.initial_content' => 'first chosen reply document read as a whole',
    'agent_reply_changes.content' => 'first chosen checkpoint document read as a whole',
    'webhook_deliveries.payload' => 'event body',
    'webhook_endpoints.events' => 'filtered in PHP after loading the endpoints of a space',
    'webhook_endpoints.data_allowlist' => 'filtered in PHP after loading the endpoints of a space',
    'webhook_endpoints.scope_allowlist' => 'filtered in PHP after loading the endpoints of a space',
    'space_state.table_map' => 'drift diagnostics',
    'schema_registry.depends_on' => 'lifecycle metadata read as a whole',
    'schema_registry.tables' => 'lifecycle metadata read as a whole',
    'audit_records.target' => 'audit record body',
    'categories.config' => 'settings read as a whole',
    'topics.seo_meta' => 'SEO data read as a whole',
];

/** @return list<string> logical `table.column` of every json/jsonb column the recorded schema creates */
function schemaJsonColumns(SchemaSpace $space, ExpectedSchema $recorded, array $logicalTables): array
{
    $found = [];

    foreach ($recorded->tables as $name => $table) {
        $logical = array_search($name, array_combine($logicalTables, array_map($space->databaseTable(...), $logicalTables)), true);

        foreach ($table['columns'] as $column => $shape) {
            if (in_array($shape['type'], ['json', 'jsonb'], true)) {
                $found[] = ($logical === false ? $name : $logical).'.'.$column;
            }
        }
    }

    return $found;
}

it('allows JSON columns only from the documented allowlist', function (): void {
    $compiled = SchemaDdl::compile([
        new SchemaSpace('default', true, 'testing', '', IdStrategy::Uuid7, 'chatom'),
        new SchemaSpace('forum', false, 'testing', '', IdStrategy::Uuid7, 'chatom_forum'),
    ], withRegistry: true);
    $runner = new SchemaStepRunner($compiled, app('db'));
    $found = [];

    foreach (['default', 'forum'] as $id) {
        $space = $compiled->space($id);
        $recorded = $runner->record($space, $compiled->plan($id), DB::connection('testing'));
        $logical = array_merge(...array_map(static fn (array $component): array => $component['tables'], array_values(array_filter(
            $compiled->components,
            static fn (string $component): bool => $compiled->applies($id, $component),
            ARRAY_FILTER_USE_KEY,
        ))));
        array_push($found, ...schemaJsonColumns($space, $recorded, $logical));
    }
    $found = array_values(array_unique($found));
    sort($found);

    expect(array_values(array_diff($found, array_keys(SCHEMA_JSON_ALLOWLIST))))->toBe([])
        ->and(array_values(array_diff(array_keys(SCHEMA_JSON_ALLOWLIST), $found)))->toBe([]);
});

it('flags a JSON column outside the allowlist in the negative fixture', function (): void {
    $space = new SchemaSpace('probe', false, 'testing', '', IdStrategy::Ulid, 'probe');
    $writer = new RecordingSchemaWriter(DB::connection('testing'));
    (new StatusJsonStep)->up(SpaceSchemaFactory::make($space, 'probe', ['status_table'], [], $writer));

    $violations = array_diff(schemaJsonColumns($space, $writer->schema, ['status_table']), array_keys(SCHEMA_JSON_ALLOWLIST));

    expect(array_values($violations))->toBe(['status_table.status']);
});
