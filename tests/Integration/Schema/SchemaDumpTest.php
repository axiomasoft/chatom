<?php

declare(strict_types=1);

use Chatom\Tests\Support\Schema\SchemaDump;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

it('reads and cleans up physical table names with a connection prefix', function (): void {
    config(['database.connections.dump_prefixed' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 'wire_', 'foreign_key_constraints' => true]]);
    $connection = DB::connection('dump_prefixed');
    $builder = $connection->getSchemaBuilder();
    $builder->create('dump_fixture', static function (Blueprint $table): void {
        $table->integer('id');
        $table->string('label');
        $table->index('label', 'wire_dump_fixture_label_idx');
    });

    try {
        expect(SchemaDump::normalize($connection, 'wire_dump_'))->toContain('== wire_dump_fixture')->toContain('I wire_dump_fixture_label_idx(label)');
    } finally {
        SchemaDump::dropPrefixed($connection, 'wire_dump_');
    }
    expect($builder->hasTable('dump_fixture'))->toBeFalse();
});

it('includes PostgreSQL function bodies and trigger enablement in the equality oracle', function (): void {
    $connection = DB::connection('testing');

    if ($connection->getDriverName() !== 'pgsql') {
        $this->markTestSkipped('PostgreSQL functions and trigger enablement');
    }
    SchemaDump::dropPrefixed($connection, 'dump_');

    try {
        DB::statement('create table dump_fixture (id integer)');
        DB::unprepared('create function dump_guard() returns trigger language plpgsql as $$ begin return new; end; $$');
        DB::statement('create trigger dump_guard before insert on dump_fixture for each row execute function dump_guard()');
        $before = SchemaDump::normalize($connection, 'dump_');
        DB::unprepared('create or replace function dump_guard() returns trigger language plpgsql as $$ begin new.id := new.id + 1; return new; end; $$');
        $changedFunction = SchemaDump::normalize($connection, 'dump_');
        expect($changedFunction)->not->toBe($before);

        DB::statement('alter table dump_fixture disable trigger dump_guard');
        expect(SchemaDump::normalize($connection, 'dump_'))->not->toBe($changedFunction);

        DB::statement('drop table dump_fixture');
        expect(SchemaDump::normalize($connection, 'dump_'))->toContain('FUNCTION')->toContain('new.id + 1');
    } finally {
        SchemaDump::dropPrefixed($connection, 'dump_');
    }
});
