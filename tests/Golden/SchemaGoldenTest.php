<?php

declare(strict_types=1);

use Chatom\Tests\Golden\Support\GoldenFiles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

// Objects an extension owns (for example pg_stat_statements, which the bench metrics may install) are not part of the Chatom schema.
it('preserves the PostgreSQL default space schema', function (): void {
    if (DB::connection()->getDriverName() !== 'pgsql') {
        $this->markTestSkipped('Schema golden requires isolated PostgreSQL; SQLite cannot represent its SQL contracts.');
    }
    $columns = DB::select(<<<'SQL'
select table_name, column_name, data_type, is_nullable,
       regexp_replace(coalesce(column_default, ''), 'nextval\(''[^'']+''::regclass\)', 'nextval(<sequence>)', 'g') as column_default
from information_schema.columns where table_schema = 'public' and table_name <> 'migrations'
  and not exists (select 1 from pg_class ext join pg_depend dep on dep.objid = ext.oid and dep.deptype = 'e' where ext.relnamespace = 'public'::regnamespace and ext.relname = table_name)
order by table_name, column_name
SQL);
    $indexes = DB::select("select tablename, indexname, indexdef from pg_indexes where schemaname = 'public' and tablename <> 'migrations' and not exists (select 1 from pg_class ext join pg_depend dep on dep.objid = ext.oid and dep.deptype = 'e' where ext.relnamespace = 'public'::regnamespace and ext.relname = tablename) order by tablename, indexname");
    $constraints = DB::select(<<<'SQL'
select tc.table_name, tc.constraint_name, tc.constraint_type,
       string_agg(kcu.column_name, ',' order by kcu.ordinal_position) as columns
from information_schema.table_constraints tc
left join information_schema.key_column_usage kcu
  on kcu.constraint_name = tc.constraint_name and kcu.table_schema = tc.table_schema and kcu.table_name = tc.table_name
where tc.table_schema = 'public' and tc.table_name <> 'migrations'
  and not exists (select 1 from pg_class ext join pg_depend dep on dep.objid = ext.oid and dep.deptype = 'e' where ext.relnamespace = 'public'::regnamespace and ext.relname = tc.table_name)
group by tc.table_name, tc.constraint_name, tc.constraint_type
order by tc.table_name, tc.constraint_name
SQL);
    // information_schema fabricates OID-based names for NOT NULL checks (also is_nullable above).
    foreach ($constraints as $constraint) {
        if (str_ends_with($constraint->constraint_name, '_not_null')) {
            $constraint->constraint_name = '<not-null>';
        }
    }
    usort($constraints, fn (object $left, object $right): int => [$left->table_name, $left->constraint_name, $left->constraint_type, $left->columns] <=> [$right->table_name, $right->constraint_name, $right->constraint_type, $right->columns]);
    $schema = json_decode(json_encode(compact('columns', 'indexes', 'constraints'), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
    $registry = [];

    // The frozen schema predates the registry. Assert its complete addition separately, then compare every older object unchanged.
    foreach (['columns' => 'table_name', 'indexes' => 'tablename', 'constraints' => 'table_name'] as $part => $tableKey) {
        $registry[$part] = array_values(array_filter($schema[$part], static fn (array $row): bool => $row[$tableKey] === 'chatom_schema_registry'));
        $schema[$part] = array_values(array_filter($schema[$part], static fn (array $row): bool => $row[$tableKey] !== 'chatom_schema_registry'));
    }
    $registryColumns = [
        'applied_at' => 'timestamp without time zone',
        'component' => 'character varying',
        'connection' => 'character varying',
        'depends_on' => 'json',
        'migration' => 'character varying',
        'space' => 'character varying',
        'step' => 'character varying',
        'tables' => 'json',
    ];
    expect($registry)->toBe([
        'columns' => array_map(static fn (string $name, string $type): array => [
            'table_name' => 'chatom_schema_registry', 'column_name' => $name, 'data_type' => $type, 'is_nullable' => 'NO', 'column_default' => '',
        ], array_keys($registryColumns), array_values($registryColumns)),
        'indexes' => [
            ['tablename' => 'chatom_schema_registry', 'indexname' => 'chatom_schema_registry_pkey', 'indexdef' => 'CREATE UNIQUE INDEX chatom_schema_registry_pkey ON public.chatom_schema_registry USING btree (migration)'],
            ['tablename' => 'chatom_schema_registry', 'indexname' => 'chatom_schema_registry_space_component_idx', 'indexdef' => 'CREATE INDEX chatom_schema_registry_space_component_idx ON public.chatom_schema_registry USING btree (space, component)'],
        ],
        'constraints' => [
            ...array_fill(0, 8, ['table_name' => 'chatom_schema_registry', 'constraint_name' => '<not-null>', 'constraint_type' => 'CHECK', 'columns' => null]),
            ['table_name' => 'chatom_schema_registry', 'constraint_name' => 'chatom_schema_registry_pkey', 'constraint_type' => 'PRIMARY KEY', 'columns' => 'migration'],
        ],
    ]);
    // V2 is append-only: compare its complete addition separately and retain the
    // original baseline so an unrelated V1 change cannot be accepted with it.
    $addedTables = ['chatom_message_hides', 'chatom_forum_message_hides'];
    $addedColumns = [
        'chatom_attachments' => ['position'],
        'chatom_forum_attachments' => ['position'],
        'chatom_forum_topic_user_state' => ['last_seen_message_id', 'last_seen_created_at'],
    ];
    $addedIndexes = [
        'chatom_forum_flags_open_queue_idx',
        'chatom_forum_members_actor_type_active_idx',
        'chatom_forum_outbox_deliveries_prune_idx',
        'chatom_forum_outbox_prune_idx',
        'chatom_forum_receipts_delivery_intent_idx',
        'chatom_forum_receipts_prune_idx',
        'chatom_forum_search_projection_state_chan_dest_idx',
        'chatom_forum_topics_cat_hot_key_idx',
        'chatom_forum_topics_cat_top_key_idx',
        'chatom_forum_topics_rerank_chan_idx',
        'chatom_forum_webhook_deliveries_endpoint_status_idx',
        'chatom_forum_webhook_deliveries_prune_idx',
        'chatom_forum_webhook_endpoints_space_active_idx',
        'chatom_members_actor_type_active_idx',
        'chatom_outbox_deliveries_prune_idx',
        'chatom_outbox_prune_idx',
        'chatom_receipts_delivery_intent_idx',
        'chatom_receipts_prune_idx',
        'chatom_webhook_deliveries_endpoint_status_idx',
        'chatom_webhook_deliveries_prune_idx',
        'chatom_webhook_endpoints_space_active_idx',
    ];
    $v2 = [];
    foreach (['columns' => 'table_name', 'indexes' => 'tablename', 'constraints' => 'table_name'] as $part => $tableKey) {
        $isAddition = static fn (array $row): bool => in_array($row[$tableKey], $addedTables, true)
            || ($part === 'columns' && in_array($row['column_name'], $addedColumns[$row[$tableKey]] ?? [], true))
            || ($part === 'indexes' && in_array($row['indexname'] ?? '', $addedIndexes, true));
        $v2[$part] = array_values(array_filter($schema[$part], $isAddition));
        $schema[$part] = array_values(array_filter($schema[$part], static fn (array $row): bool => ! $isAddition($row)));
    }
    GoldenFiles::assert('schema/pgsql-default.json', $schema);
    GoldenFiles::assert('schema/pgsql-v2-additions.json', $v2);
});
