<?php

declare(strict_types=1);

use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Enums\IdStrategy;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Data\SchemaPaths;
use Chatom\Schema\Internal\Services\SchemaMigrationFiles;
use Chatom\Tests\Support\Schema\CompilesTestSpaces;
use Chatom\Tests\Support\Schema\SchemaDdl;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    CompilesTestSpaces::reset();
    CompilesTestSpaces::bind($this->app);
    $this->directory = CompilesTestSpaces::directory($this->app);
    $this->app['migrator']->path($this->directory);
});

afterEach(function (): void {
    CompilesTestSpaces::reset();
    (new Filesystem)->deleteDirectory($this->directory);
});

function syncCommand(array $options = []): array
{
    $code = Artisan::call('chatom:schema:sync', $options);

    return [$code, Artisan::output()];
}

/** @return array{0: int, 1: array<string, int>} exit code and the non-zero file counts by status */
function syncCounts(array $options = []): array
{
    $code = Artisan::call('chatom:schema:sync', [...$options, '--json' => true]);
    $counts = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR)['counts'];

    return [$code, array_filter($counts)];
}

it('synchronizes an external component in default space without duplicating supplied migrations', function (): void {
    $compiled = CompilesTestSpaces::bind($this->app, [], withDefault: true);
    $plans = $compiled->plan('default');
    $files = new Filesystem;
    $files->ensureDirectoryExists($this->directory.'/supplied');
    foreach (array_slice($plans, 0, 2) as $step) {
        $files->put($this->directory.'/supplied/'.$step->migration.'.php',
            SchemaMigrationFiles::render($step));
    }
    $this->app['migrator']->path($this->directory.'/supplied');

    expect(syncCounts(['--space' => 'default', '--check' => true]))->toBe([1, ['present' => 2, 'would-write' => 1]])
        ->and(syncCounts(['--space' => 'default']))->toBe([0, ['present' => 2, 'written' => 1]])
        ->and(glob($this->directory.'/*.php'))->toHaveCount(1)
        ->and(syncCounts(['--space' => 'default', '--check' => true]))->toBe([0, ['present' => 3]]);

    $path = $this->directory.'/'.$plans[2]->migration.'.php';
    $files->put($path, '<?php // changed default-space file');
    [$code, $output] = syncCommand(['--space' => 'default']);
    expect($code)->toBe(1)->and($output)->toContain('Changed')->toContain('left unchanged')
        ->and($files->get($path))->toBe('<?php // changed default-space file');
});

it('fails the check before writing and passes after', function (): void {
    expect(syncCounts(['--check' => true]))->toBe([1, ['would-write' => 3]])
        ->and(glob($this->directory.'/*.php') ?: [])->toBe([])
        ->and(syncCounts())->toBe([0, ['written' => 3]])
        ->and(glob($this->directory.'/*.php'))->toHaveCount(3)
        ->and(syncCounts(['--check' => true]))->toBe([0, ['present' => 3]]);
});

it('prints a summary, lists only files that need action, and lists written files with -v', function (): void {
    [$code, $output] = syncCommand(['--check' => true]);

    expect($code)->toBe(1)
        ->and($output)->toContain('Missing')->toContain('3 migration files missing, 0 up to date. Run chatom:schema:sync to write them.')
        ->and($output)->not->toContain('{');

    [$code, $output] = syncCommand();

    expect($code)->toBe(0)
        ->and($output)->toContain('Wrote 3 migration files, 0 already up to date.')
        ->and($output)->not->toContain('_chatom_sales_');

    [$code, $output] = syncCommand(['--check' => true]);

    expect($code)->toBe(0)->and($output)->toContain('3 migration files up to date.');

    (new Filesystem)->cleanDirectory($this->directory);
    expect(Artisan::call('chatom:schema:sync', ['-v' => true]))->toBe(0)
        ->and(Artisan::output())->toContain('Wrote')->toContain('_chatom_sales_');
});

it('limits the work to one space', function (): void {
    CompilesTestSpaces::bind($this->app, ['sales', 'crm']);

    expect(syncCounts(['--space' => 'crm']))->toBe([0, ['written' => 3]])
        ->and(glob($this->directory.'/*_chatom_crm_*.php'))->toHaveCount(3)
        ->and(glob($this->directory.'/*_chatom_sales_*.php') ?: [])->toBe([]);
});

it('makes a newly created migration directory visible to migrate in the same process', function (): void {
    $directory = $this->directory.'/first-install';
    $baseline = $this->app->make(RuntimeDefinitions::class)->compiledSchema;
    $compiled = SchemaDdl::compile([
        ...array_values($baseline->spaces),
        new SchemaSpace('sales', false, 'testing', '', IdStrategy::Ulid, 'sales'),
    ], withRegistry: true);
    $this->app->instance(CompiledSchema::class, $compiled);
    $this->app->instance(SchemaPaths::class, new SchemaPaths($directory));
    expect($this->app['migrator']->paths())->not->toContain($directory);

    [$code] = syncCommand();

    expect($code)->toBe(0)->and($this->app['migrator']->paths())->toContain($directory);

    try {
        expect(Artisan::call('migrate'))->toBe(0)
            ->and(Schema::hasTable('sales_channels'))->toBeTrue();
    } finally {
        Artisan::call('migrate:reset');
    }
});

it('reports a changed file as a conflict and leaves it alone', function (): void {
    syncCommand();
    $file = $this->directory.'/2026_10_01_000002_chatom_sales_core_create_fixture.php';
    file_put_contents($file, "<?php\n// edited by hand\n");

    [$code, $output] = syncCommand();

    expect($code)->toBe(1)->and($output)->toContain('Changed')->toContain('left unchanged')
        ->and(file_get_contents($file))->toBe("<?php\n// edited by hand\n");
});

it('preserves a changed file in a directory not yet registered with the migrator', function (bool $check): void {
    $directory = $this->directory.'/first-install';
    (new Filesystem)->ensureDirectoryExists($directory);
    $step = app(CompiledSchema::class)->plan('sales')[0];
    $path = $directory.'/'.$step->migration.'.php';
    $content = "<?php\n// edited by hand\n";
    file_put_contents($path, $content);
    $this->app->instance(SchemaPaths::class, new SchemaPaths($directory));
    expect($this->app['migrator']->paths())->not->toContain($directory);

    [$code, $output] = syncCommand(['--check' => $check]);

    expect($code)->toBe(1)->and($output)->toContain('Changed')->toContain('left unchanged')
        ->and(file_get_contents($path))->toBe($content);
})->with([false, true]);

it('has nothing to write while no schema component is registered', function (): void {
    $this->app->forgetInstance(CompiledSchema::class);
    $this->app->bind(CompiledSchema::class, static fn (): CompiledSchema => new CompiledSchema([], [], []));

    [$code, $output] = syncCommand(['--check' => true]);

    expect($code)->toBe(0)->and($output)->toContain('0 migration files up to date.');
});
