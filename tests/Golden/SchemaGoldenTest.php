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
    GoldenFiles::assert('schema/pgsql-default.json', json_decode(json_encode(compact('columns', 'indexes', 'constraints'), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR));
});
