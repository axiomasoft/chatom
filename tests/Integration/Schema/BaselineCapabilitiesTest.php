<?php

declare(strict_types=1);

use Chatom\Schema\Internal\Console\MigrationJournal;
use Chatom\Schema\Internal\Services\SchemaDoctor;
use Chatom\Tests\Support\Schema\SchemaDoctorHarness as Harness;
use Chatom\Tests\Support\Schema\SchemaDump;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

it('proves the complete installed V1 baseline clean', function (): void {
    if (! Harness::provable()) {
        $this->markTestSkipped('PostgreSQL 16/17/18 and MySQL 8.4/9.7 catalog capabilities');
    }
    Harness::migrateApplication();

    try {
        $doctor = app(SchemaDoctor::class);
        $journal = app(MigrationJournal::class)->ran();
        $rows = [];
        foreach (['default', 'forum'] as $space) {
            foreach ($doctor->inspect($space, $journal) as $finding) {
                $rows[] = $finding->line();
            }
        }
        expect($rows)->toBe([]);
        $beforeJournal = DB::table('migrations')->orderBy('id')->get()->toArray();
        $beforeDdl = SchemaDump::normalize(DB::connection('testing'), 'chatom_');
        foreach (['default' => 'chatom_space_state', 'forum' => 'chatom_forum_space_state'] as $space => $table) {
            DB::table($table)->where('space', $space)->update(['fingerprint' => str_repeat('0', 64), 'table_prefix' => 'before_manual_rename']);
            expect(Artisan::call('chatom:schema:repair', ['--space' => $space, '--accept-definition' => true]))->toBe(0);
            expect($doctor->inspect($space, $journal))->toBe([]);
        }
        expect(DB::table('migrations')->orderBy('id')->get()->toArray())->toEqual($beforeJournal)
            ->and(SchemaDump::normalize(DB::connection('testing'), 'chatom_'))->toBe($beforeDdl);
    } finally {
        Harness::resetApplication();
    }
});
