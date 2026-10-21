<?php

declare(strict_types=1);

use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Schema\Enums\IdStrategy;
use Chatom\Schema\Internal\Data\SchemaPaths;
use Chatom\Schema\Internal\Services\ColumnShape;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    $this->publishedConfig = $this->app->configPath('chatom.php');
    $this->hadConfig = is_file($this->publishedConfig);
    $this->originalMigrationsPath = app(SchemaPaths::class)->spaceMigrations;
    $this->environmentPath = $this->app->environmentPath();
    $this->installDirectory = sys_get_temp_dir().'/chatom-install-'.getmypid().'-'.bin2hex(random_bytes(4));
    (new Filesystem)->makeDirectory($this->installDirectory);
    $this->app->useEnvironmentPath($this->installDirectory);
    file_put_contents($this->app->environmentFilePath(), "APP_ENV=testing\nCHATOM_ID_STRATEGY=uuid7\n");
    config(['chatom.migrations.path' => $this->installDirectory.'/migrations']);
    $this->app->instance(SchemaPaths::class, new SchemaPaths($this->installDirectory.'/migrations'));
});

afterEach(function (): void {
    Artisan::call('migrate:reset');
    $this->app->useEnvironmentPath($this->environmentPath);
    (new Filesystem)->deleteDirectory($this->installDirectory);

    if (! $this->hadConfig) {
        (new Filesystem)->delete($this->publishedConfig);
    }
});

it('uses the chosen strategy for immediate migration and newly generated space files', function (string $strategy): void {
    Artisan::call('migrate:reset');
    (new Filesystem)->deleteDirectory($this->originalMigrationsPath);
    expect(is_dir($this->installDirectory.'/migrations'))->toBeFalse();

    $this->artisan('chatom:install')
        ->expectsChoice('Primary key strategy?', $strategy, ['uuid7', 'ulid', 'bigint'])
        ->expectsConfirmation('Run migrations now?', 'yes')
        ->assertSuccessful();

    $definitions = app(RuntimeDefinitions::class);
    $columns = array_column(Schema::getColumns('chatom_channels'), null, 'name');
    $driver = DB::connection()->getDriverName();
    $type = $strategy === 'ulid' ? 'char' : ($driver === 'sqlite' ? 'integer' : 'bigint');
    $state = DB::table('chatom_space_state')->where('space', 'default')->first();
    expect($definitions->compiledSchema->space('default')->idStrategy)->toBe(IdStrategy::from($strategy))
        ->and(ColumnShape::actual($driver, $columns['id']))->toContain($type)
        ->and($state->fingerprint)->toBe($definitions->compiledSchema->space('default')->fingerprint())
        ->and(Schema::hasTable('chatom_forum_topics'))->toBeTrue()
        ->and(is_dir($this->installDirectory.'/migrations'))->toBeTrue()
        ->and(file_get_contents($this->app->environmentFilePath()))->toContain('CHATOM_ID_STRATEGY='.$strategy);

    // The next process reads the persisted CHATOM_ID_STRATEGY; the installer never rewrites live config.
    expect(config('chatom.ids.default'))->not->toBe($strategy);
    ChatomConfig::set('chatom.ids.default', $strategy);
    expect(Artisan::call('migrate'))->toBe(0);
})->with([
    'ulid' => ['ulid'],
    'bigint' => ['bigint'],
]);

it('refuses changing an installed strategy before updating the environment or journal', function (): void {
    expect(Artisan::call('migrate'))->toBe(0);
    $before = DB::table('migrations')->orderBy('id')->get()->toArray();
    $environment = file_get_contents($this->app->environmentFilePath());

    $this->artisan('chatom:install')
        ->expectsChoice('Primary key strategy?', 'bigint', ['uuid7', 'ulid', 'bigint'])
        ->expectsOutputToContain('changed after its first migrate')
        ->assertFailed();

    expect(config('chatom.ids.default'))->toBe('uuid7')
        ->and(file_get_contents($this->app->environmentFilePath()))->toBe($environment)
        ->and(DB::table('migrations')->orderBy('id')->get()->toArray())->toEqual($before);
});

it('stops before migration when synchronizing a file reports a conflict', function (): void {
    $step = app(RuntimeDefinitions::class)->compiledSchema->plan('forum')[0];
    (new Filesystem)->ensureDirectoryExists($this->installDirectory.'/migrations');
    $path = $this->installDirectory.'/migrations/'.$step->migration.'.php';
    $content = "<?php\n// edited by hand\n";
    file_put_contents($path, $content);
    $this->app['migrator']->path($this->installDirectory.'/migrations');
    $before = DB::table('migrations')->orderBy('id')->get()->toArray();

    try {
        $this->artisan('chatom:install')
            ->expectsChoice('Primary key strategy?', 'uuid7', ['uuid7', 'ulid', 'bigint'])
            ->expectsOutputToContain('left unchanged')
            ->assertFailed();

        expect(file_get_contents($path))->toBe($content)
            ->and(DB::table('migrations')->orderBy('id')->get()->toArray())->toEqual($before);
    } finally {
        // Do not let Testbench rollback evaluate the intentionally invalid migration file.
        unlink($path);
    }
});

it('syncs the schema files instead of publishing migrations', function (): void {
    $this->artisan('chatom:install')
        ->expectsChoice('Primary key strategy?', 'uuid7', ['uuid7', 'ulid', 'bigint'])
        ->expectsConfirmation('Run migrations now?', 'no')
        ->expectsOutputToContain('chatom:schema:sync')
        ->doesntExpectOutputToContain('chatom-migrations')
        ->assertSuccessful();
});

it('can prepare an install with the configured strategy without connecting to the database', function (): void {
    $database = $this->app->make('db');
    $offline = Mockery::mock($database);
    $offline->shouldNotReceive('connection');
    $this->app->instance('db', $offline);

    try {
        $this->artisan('chatom:install')
            ->expectsChoice('Primary key strategy?', 'uuid7', ['uuid7', 'ulid', 'bigint'])
            ->expectsConfirmation('Run migrations now?', 'no')
            ->assertSuccessful();
    } finally {
        $this->app->instance('db', $database);
    }
});

it('leaves the deferred registry reconciliation to a later sync after an offline install without migrations', function (): void {
    expect(Artisan::call('migrate'))->toBe(0);
    $table = app(RuntimeDefinitions::class)->compiledSchema->space('default')->table('schema_registry');
    $registry = static fn (): array => DB::table($table)->orderBy('migration')
        ->get(['migration', 'space', 'connection', 'component', 'step', 'depends_on', 'tables'])
        ->map(static fn (object $row): array => (array) $row)->all();
    $journal = static fn (): array => DB::table('migrations')->orderBy('id')->get()->toArray();
    $installed = $registry();
    $registryStep = '2026_10_20_000001_chatom_default_registry_create_schema_registry';

    // Mimic an installation whose steps were applied before the registry existed: journal and tables stay, rows go.
    expect(array_column($installed, 'migration'))->toContain($registryStep);
    DB::table($table)->whereIn('migration', array_column($installed, 'migration'))->delete();
    expect($registry())->toBe([]);
    $applied = $journal();

    $database = $this->app->make('db');
    $offline = Mockery::mock($database);
    $offline->shouldNotReceive('connection');
    $this->app->instance('db', $offline);

    try {
        $this->artisan('chatom:install')
            ->expectsChoice('Primary key strategy?', 'uuid7', ['uuid7', 'ulid', 'bigint'])
            ->expectsConfirmation('Run migrations now?', 'no')
            ->assertSuccessful();
    } finally {
        $this->app->instance('db', $database);
    }

    // The install neither reconciled the registry nor touched the journal.
    expect($registry())->toBe([])
        ->and($journal())->toEqual($applied);

    // A normal public sync afterwards, on the same application, is not affected by the install's one-shot deferral.
    expect(Artisan::call('chatom:schema:sync'))->toBe(0)
        ->and($registry())->toBe($installed)
        ->and($journal())->toEqual($applied);

    // And it stays idempotent: a second sync adds nothing.
    expect(Artisan::call('chatom:schema:sync'))->toBe(0)
        ->and($registry())->toBe($installed)
        ->and($journal())->toEqual($applied);
});

it('names the sync and migrate follow-up in the next steps', function (): void {
    $this->artisan('chatom:install')
        ->expectsChoice('Primary key strategy?', 'uuid7', ['uuid7', 'ulid', 'bigint'])
        ->expectsConfirmation('Run migrations now?', 'no')
        ->expectsOutputToContain('chatom:schema:sync && php artisan migrate')
        ->assertSuccessful();
});

it('registers no migration publish group in any package', function (): void {
    Artisan::call('vendor:publish', ['--tag' => 'chatom-migrations']);

    expect(Artisan::output())->toContain('No publishable resources');
});
