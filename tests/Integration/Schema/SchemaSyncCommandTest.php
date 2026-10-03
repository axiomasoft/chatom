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

    [$code, $output] = syncCommand(['--space' => 'default', '--check' => true]);
    expect($code)->toBe(1)->and($output)->toContain('{"present":2,"would-write":1}');
    [$code, $output] = syncCommand(['--space' => 'default']);
    expect($code)->toBe(0)->and($output)->toContain('{"present":2,"written":1}')
        ->and(glob($this->directory.'/*.php'))->toHaveCount(1);
    [$code, $output] = syncCommand(['--space' => 'default', '--check' => true]);
    expect($code)->toBe(0)->and($output)->toContain('{"present":3}');

    $path = $this->directory.'/'.$plans[2]->migration.'.php';
    $files->put($path, '<?php // changed default-space file');
    [$code, $output] = syncCommand(['--space' => 'default']);
    expect($code)->toBe(1)->and($output)->toContain('conflict')
        ->and($files->get($path))->toBe('<?php // changed default-space file');
});

it('fails the check before writing and passes after', function (): void {
    [$code, $output] = syncCommand(['--check' => true]);

    expect($code)->toBe(1)->and($output)->toContain('would-write')->toContain('{"would-write":3}')
        ->and(glob($this->directory.'/*.php') ?: [])->toBe([]);

    [$code, $output] = syncCommand();

    expect($code)->toBe(0)->and($output)->toContain('{"written":3}')
        ->and(glob($this->directory.'/*.php'))->toHaveCount(3);

    [$code, $output] = syncCommand(['--check' => true]);

    expect($code)->toBe(0)->and($output)->toContain('{"present":3}');
});

it('limits the work to one space', function (): void {
    CompilesTestSpaces::bind($this->app, ['sales', 'crm']);

    [, $output] = syncCommand(['--space' => 'crm']);

    expect($output)->toContain('{"written":3}')
        ->and(glob($this->directory.'/*_chatom_crm_*.php'))->toHaveCount(3)
        ->and(glob($this->directory.'/*_chatom_sales_*.php') ?: [])->toBe([]);
});

it('makes a newly created migration directory visible to migrate in the same process', function (): void {
    $directory = $this->directory.'/first-install';
    $baseline = $this->app->make(RuntimeDefinitions::class)->compiledSchema;
    $compiled = SchemaDdl::compile([
        ...array_values($baseline->spaces),
        new SchemaSpace('sales', false, 'testing', '', IdStrategy::Ulid, 'sales'),
    ]);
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

    expect($code)->toBe(1)->and($output)->toContain('conflict')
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

    expect($code)->toBe(1)->and($output)->toContain('conflict')
        ->and(file_get_contents($path))->toBe($content);
})->with([false, true]);

it('has nothing to write while no schema component is registered', function (): void {
    $this->app->forgetInstance(CompiledSchema::class);
    $this->app->bind(CompiledSchema::class, static fn (): CompiledSchema => new CompiledSchema([], [], []));

    [$code, $output] = syncCommand(['--check' => true]);

    expect($code)->toBe(0)->and($output)->toContain('chatom:schema:sync []');
});
