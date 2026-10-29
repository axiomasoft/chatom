<?php

declare(strict_types=1);

use Chatom\Errors\Enums\ErrorCode;
use Chatom\Schema\Exceptions\SchemaStateException;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Services\SchemaMigrationFiles;
use Chatom\Schema\Internal\Services\SchemaStepRunner;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Support\Schema\CompilesTestSpaces;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const SALES_MIGRATIONS = [
    '2026_10_01_000001_chatom_sales_core_create_space_state',
    '2026_10_01_000002_chatom_sales_core_create_fixture',
    '2026_10_01_000301_chatom_sales_notes_create_notes',
];

beforeEach(function (): void {
    CompilesTestSpaces::reset();
    $this->schema = CompilesTestSpaces::bind($this->app);
    $this->directory = CompilesTestSpaces::directory($this->app);
    $this->files = new SchemaMigrationFiles(new Filesystem);
});

afterEach(function (): void {
    CompilesTestSpaces::reset();
    (new Filesystem)->deleteDirectory($this->directory);
});

function stepMigrate(string $directory, string $command = 'migrate'): string
{
    Artisan::call($command, ['--path' => $directory, '--realpath' => true]);

    return Artisan::output();
}

/** @return list<string> */
function chatomJournal(): array
{
    return DB::table('migrations')->where('migration', 'like', '%_chatom_sales_%')->orderBy('migration')->pluck('migration')->all();
}

it('writes thin files whose content is the pure rendering of the step', function (): void {
    $report = $this->files->sync($this->schema, $this->directory, [], false, 'sales');

    expect(array_count_values(array_map(static fn (array $row): string => $row['status']->value, $report)))->toBe(['written' => 3])
        ->and(array_column($report, 'migration'))->toBe(SALES_MIGRATIONS);

    $content = file_get_contents($this->directory.'/'.SALES_MIGRATIONS[1].'.php');

    expect($content)->toBe(SchemaMigrationFiles::render($this->schema->find('sales', 'core', '2026_10_01_000002_create_fixture')))
        ->and($content)->toContain("protected string \$space = 'sales';")
        ->and($content)->toContain("protected string \$component = 'core';")
        ->and($content)->toContain("protected string \$step = '2026_10_01_000002_create_fixture';");
});

it('reports every file present after a write and never overwrites', function (): void {
    $this->files->sync($this->schema, $this->directory, [], false, 'sales');
    $existing = $this->app['migrator']->getMigrationFiles([$this->directory]);

    expect(array_count_values(array_map(static fn (array $row): string => $row['status']->value, $this->files->sync($this->schema, $this->directory, $existing, true, 'sales'))))->toBe(['present' => 3]);
});

it('migrates in name order into the space connection and the single journal', function (): void {
    $this->files->sync($this->schema, $this->directory, [], false, 'sales');

    stepMigrate($this->directory);

    expect(chatomJournal())->toBe(SALES_MIGRATIONS)
        ->and(Schema::hasTable('sales_space_state'))->toBeTrue()
        ->and(Schema::hasTable('sales_fixture'))->toBeTrue()
        ->and(Schema::hasTable('sales_notes'))->toBeTrue()
        ->and(DB::table('sales_space_state')->value('fingerprint'))->toBe($this->schema->space('sales')->fingerprint());
});

it('is idempotent', function (): void {
    $this->files->sync($this->schema, $this->directory, [], false, 'sales');
    stepMigrate($this->directory);

    expect(stepMigrate($this->directory))->toContain('Nothing to migrate');
});

it('refuses a step whose objects exist without a journal row', function (): void {
    $this->files->sync($this->schema, $this->directory, [], false, 'sales');
    stepMigrate($this->directory);
    DB::table('migrations')->where('migration', SALES_MIGRATIONS[1])->delete();

    try {
        stepMigrate($this->directory);
        $this->fail('expected SchemaStateException');
    } catch (SchemaStateException $exception) {
        expect($exception->errorCode())->toBe(ErrorCode::SchemaConflict->value)
            ->and($exception->getMessage())->toContain('sales_fixture')->toContain('chatom:schema:repair');
    }
});

it('refuses a later step when the space definition drifted', function (): void {
    $runner = app(SchemaStepRunner::class);
    $runner->up('sales', 'core', '2026_10_01_000001_create_space_state');
    DB::table('sales_space_state')->update(['fingerprint' => str_repeat('0', 64)]);

    try {
        $runner->up('sales', 'core', '2026_10_01_000002_create_fixture');
        $this->fail('expected SchemaStateException');
    } catch (SchemaStateException $exception) {
        expect($exception->errorCode())->toBe(ErrorCode::SpaceDefinitionDrift->value);
    }
});

it('refuses a later step before the space_state step ran', function (): void {
    expect(fn () => app(SchemaStepRunner::class)->up('sales', 'core', '2026_10_01_000002_create_fixture'))
        ->toThrow(SchemaStateException::class, 'no space_state row');
});

it('refuses a space that is not compiled', function (): void {
    expect(fn () => app(SchemaStepRunner::class)->up('ghost', 'core', '2026_10_01_000001_create_space_state'))
        ->toThrow(SchemaStateException::class, 'not a compiled schema space');
});

it('rolls every step back', function (): void {
    $this->files->sync($this->schema, $this->directory, [], false, 'sales');
    stepMigrate($this->directory);
    stepMigrate($this->directory, 'migrate:rollback');

    expect(Schema::hasTable('sales_space_state'))->toBeFalse()
        ->and(Schema::hasTable('sales_fixture'))->toBeFalse()
        ->and(Schema::hasTable('sales_notes'))->toBeFalse()
        ->and(chatomJournal())->toBe([]);
});

it('reads the compiled schema through the container', function (): void {
    expect(app(CompiledSchema::class))->toBe($this->schema)
        ->and(app(SchemaStepRunner::class)->connectionFor('sales'))->toBe('testing')
        ->and(app(SchemaStepRunner::class)->connectionFor('ghost'))->toBeNull();
});

it('appends an upgrade to a populated prefix without changing previous steps rows or journal identities', function (): void {
    $full = $this->schema;
    $prefix = new CompiledSchema(['core' => $full->components['core']], $full->spaces, ['sales' => ['core']]);
    app()->instance(CompiledSchema::class, $prefix);
    $this->files->sync($prefix, $this->directory, [], false, 'sales');
    stepMigrate($this->directory);
    $proofObservations = ['prefix_journal' => chatomJournal()];
    DB::table('sales_fixture')->insert(['id' => str_repeat('E', 26), 'label' => 'populated prefix']);
    $before = DB::table('sales_fixture')->get()->all();
    $hashes = [];
    foreach (glob($this->directory.'/*.php') ?: [] as $file) {
        $hashes[$file] = hash_file('sha256', $file);
    }
    app()->instance(CompiledSchema::class, $full);
    $existing = app('migrator')->getMigrationFiles([$this->directory]);
    $this->files->sync($full, $this->directory, $existing, false, 'sales');
    stepMigrate($this->directory);
    $proofObservations['upgraded_journal'] = chatomJournal();
    $proofObservations['fixture_rows'] = ['before' => array_map(static fn (object $row): array => get_object_vars($row), $before), 'after' => DB::table('sales_fixture')->get()->map(static fn (object $row): array => get_object_vars($row))->all()];
    $proofObservations['notes_table'] = Schema::hasTable('sales_notes');
    expect(chatomJournal())->toBe(SALES_MIGRATIONS)
        ->and(DB::table('sales_fixture')->get()->all())->toEqual($before)
        ->and(Schema::hasTable('sales_notes'))->toBeTrue();
    foreach ($hashes as $file => $hash) {
        $proofObservations['previous_files'][basename($file)] = hash_file('sha256', $file) === $hash;
        expect(hash_file('sha256', $file))->toBe($hash);
    }
    ksort($proofObservations['previous_files']);
    ConformanceProofControl::verify('tests/Integration/Schema/StepMigrationTest.php::appends an upgrade to a populated prefix without changing previous steps rows or journal identities', 'schema-step-append/v1', [
        ...$proofObservations, 'outcome' => 'accepted', 'diagnostic' => '',
    ], $this->dataName() === '' ? null : $this->dataName());
});
