<?php

declare(strict_types=1);

use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Tests\Support\Schema\SchemaDoctorHarness as Harness;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    if (Harness::driver() !== 'pgsql' || ! Harness::provable()) {
        $this->markTestSkipped('PostgreSQL 17 V1 objects');
    }
});

/** A repair refusal must preserve every journal row, even after complete table creation. */
function refuseForumObjectRepair(string $suffix, string $kind): void
{
    $step = collect(app(CompiledSchema::class)->plan('forum'))->first(static fn ($step): bool => str_ends_with($step->step, $suffix));
    expect($step)->not->toBeNull();
    $original = DB::table('migrations')->where('migration', $step->migration)->first();
    DB::table('migrations')->where('migration', $step->migration)->delete();
    $journal = DB::table('migrations')->orderBy('id')->get()->toArray();

    try {
        $code = Artisan::call('chatom:schema:repair', ['--space' => 'forum', '--component' => $step->component, '--step' => $step->step]);
        expect($code)->toBe(1)->and(Artisan::output())->toContain($kind)
            ->and(DB::table('migrations')->orderBy('id')->get()->toArray())->toEqual($journal);
    } finally {
        DB::table('migrations')->where('migration', $step->migration)->delete();
        DB::table('migrations')->insert((array) $original);
    }
}

it('refuses changed cycle-guard function bodies and catalog attributes', function (): void {
    $name = 'chatom_forum_categories_cycle_guard';
    $original = DB::selectOne('select pg_get_functiondef(?::regproc) as definition', [$name])->definition;
    $mutations = [
        'body' => [static fn () => DB::unprepared(str_replace('A taxonomy parent', 'A taxonomy  parent', $original)), 'object-definition'],
        'security' => [static fn () => DB::statement('alter function '.$name.'() security definer'), 'object-definition-unverified'],
        'volatility' => [static fn () => DB::statement('alter function '.$name.'() stable'), 'object-definition-unverified'],
        'settings' => [static fn () => DB::statement('alter function '.$name.'() set search_path to public'), 'object-definition-unverified'],
    ];
    foreach ($mutations as [$change, $kind]) {
        try {
            $change();
            refuseForumObjectRepair('_create_categories', $kind);
        } finally {
            DB::unprepared($original);
        }
    }
});

it('refuses changed trigger events, WHEN clauses and enablement', function (): void {
    $table = 'chatom_forum_categories';
    $name = $table.'_cycle_guard_trg';
    $original = DB::selectOne('select pg_get_triggerdef(oid) as definition from pg_trigger where tgname = ?', [$name])->definition;
    $mutations = [
        [static fn () => DB::statement('alter table '.$table.' disable trigger '.$name), 'object-definition-unverified'],
        [static function () use ($name, $table): void {
            DB::statement('drop trigger '.$name.' on '.$table);
            DB::statement('create trigger '.$name.' before update of parent_id on '.$table.' for each row execute function '.$table.'_cycle_guard()');
        }, 'object-definition'],
        [static function () use ($name, $table): void {
            DB::statement('drop trigger '.$name.' on '.$table);
            DB::statement('create trigger '.$name.' before insert or update of parent_id on '.$table.' for each row when (new.parent_id is not null) execute function '.$table.'_cycle_guard()');
        }, 'object-definition-unverified'],
    ];
    foreach ($mutations as [$change, $kind]) {
        try {
            $change();
            refuseForumObjectRepair('_create_categories', $kind);
        } finally {
            DB::statement('drop trigger '.$name.' on '.$table);
            DB::statement($original);
        }
    }
});

it('refuses generated-expression and GIN-method drift', function (): void {
    $table = 'chatom_forum_search_document';
    $index = $table.'_search_vector_idx';
    DB::statement('drop index '.$index);
    DB::statement('create index '.$index.' on '.$table.' using btree (search_vector)');
    refuseForumObjectRepair('_create_search_document', 'index-shape');
    DB::statement('drop index '.$index);
    DB::statement('alter table '.$table.' drop column search_vector');
    DB::statement("alter table {$table} add column search_vector tsvector generated always as (to_tsvector('simple', coalesce(body_text, 'wrong'))) stored not null");
    DB::statement('create index '.$index.' on '.$table.' using gin (search_vector)');
    refuseForumObjectRepair('_create_search_document', 'column-generation');
});
