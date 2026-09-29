<?php

declare(strict_types=1);

use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Spaces\Exceptions\UnknownSpaceException;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\File;

/**
 * Drives the two registry-backed console commands end to end through Testbench's
 * Artisan kernel:
 *
 *  - chatom:space:migrations resolves a space from the container SpaceRegistry and
 *    asks SpaceMigrationGenerator to write a file. Generation output is redirected
 *    to a throwaway temp dir via config('chatom.migrations.path') so the real
 *    package migrations are never touched; the dir is wiped in afterEach.
 *  - chatom:install runs the first-run installer: it asks for the id strategy
 *    (expectsChoice) and whether to migrate (confirm), and prints next steps. We
 *    decline migrations to keep the run side-effect-light; published config/
 *    migration artefacts under the Testbench app path are removed in afterEach.
 *
 * A space is bound into the container with app()->instance() so the command's
 * injected SpaceRegistry sees it, mirroring how the singleton would be hydrated
 * from config in a real app.
 */
beforeEach(function (): void {
    $this->genDir = sys_get_temp_dir().'/chatom_cmd_'.uniqid('', true);

    ChatomConfig::set('chatom.migrations.path', $this->genDir);
    $this->publishedMigrationsBefore = (new Filesystem)->glob(database_path('migrations').'/*.php');
});

afterEach(function (): void {
    $files = new Filesystem;

    if ($files->isDirectory($this->genDir)) {
        $files->deleteDirectory($this->genDir);
    }

    // chatom:install publishes the config and base migrations into the Testbench
    // app path — remove them so a later run starts clean.
    foreach ([config_path('chatom.php')] as $published) {
        if ($files->exists($published)) {
            $files->delete($published);
        }
    }

    foreach (array_diff($files->glob(database_path('migrations').'/*.php'), $this->publishedMigrationsBefore) as $migration) {
        $files->delete($migration);
    }
});

/**
 * Bind a registry holding the given spaces into the container so the command's
 * injected SpaceRegistry resolves them.
 */
function bindRegistry(Space ...$spaces): SpaceRegistry
{
    $registry = new SpaceRegistry;

    foreach ($spaces as $space) {
        $registry = spaceRegistryFixture($registry, $space);
    }

    app()->instance(SpaceRegistry::class, $registry);

    return $registry;
}

// ---------------------------------------------------------------------------
// chatom:space:migrations
// ---------------------------------------------------------------------------

it('generates a per-space migration for a registered prefixed space', function (): void {
    bindRegistry((new Space)->id('support')->tablePrefix('support_chat'));

    $this->artisan('chatom:space:migrations', ['name' => 'support'])
        ->expectsOutputToContain('Generated per-space migration for [support].')
        ->assertExitCode(0);

    $generated = (new Filesystem)->glob($this->genDir.'/*_create_support_chat_chat_tables.php');

    expect($generated)->toHaveCount(1)
        ->and(is_file($generated[0]))->toBeTrue();
});

it('fails when the requested space is not registered', function (): void {
    bindRegistry((new Space)->id('support')->tablePrefix('support_chat'));

    $this->artisan('chatom:space:migrations', ['name' => 'ghost'])
        ->assertExitCode(1);

    // Nothing was written for the unknown space.
    expect((new Filesystem)->glob($this->genDir.'/*.php'))->toBe([]);
});

it('surfaces the unknown-space hint and writes no file for an empty registry', function (): void {
    bindRegistry();

    $this->artisan('chatom:space:migrations', ['name' => 'whatever'])
        ->expectsOutputToContain("Register its provider FQCN in config('chatom.spaces') first")
        ->assertExitCode(1);
});

it('rejects a registered prefix-less default-style space', function (): void {
    // A space without a prefix or table map writes to the shared schema and needs
    // no generated migration — the command must refuse with a non-zero exit.
    bindRegistry((new Space)->id('plain'));

    $this->artisan('chatom:space:migrations', ['name' => 'plain'])
        ->assertExitCode(1);

    expect((new Filesystem)->glob($this->genDir.'/*.php'))->toBe([]);
});

it('refuses to regenerate without --force and overwrites with it', function (): void {
    bindRegistry((new Space)->id('support')->tablePrefix('support_chat'));

    $this->artisan('chatom:space:migrations', ['name' => 'support'])->assertExitCode(0);

    // Second run without force collides on the migration name.
    $this->artisan('chatom:space:migrations', ['name' => 'support'])->assertExitCode(1);

    // With force it succeeds again.
    $this->artisan('chatom:space:migrations', ['name' => 'support', '--force' => true])->assertExitCode(0);
});

it('resolves the registry binding the generator depends on (sanity)', function (): void {
    $registry = bindRegistry((new Space)->id('support')->tablePrefix('support_chat'));

    expect(app(SpaceRegistry::class))->toBe($registry)
        ->and(fn (): Space => app(SpaceRegistry::class)->get('ghost'))
        ->toThrow(UnknownSpaceException::class);
});

// ---------------------------------------------------------------------------
// chatom:install
// ---------------------------------------------------------------------------

it('runs the installer, asks for the id strategy and declines migrations', function (): void {
    $this->artisan('chatom:install')
        ->expectsChoice('Primary key strategy?', 'ulid', ['uuid7', 'ulid', 'bigint'])
        ->expectsConfirmation('Run migrations now?', 'no')
        ->expectsOutputToContain('Using the [ulid] id strategy by default.')
        ->expectsOutputToContain('chatom installed.')
        ->assertExitCode(0);
});

it('confirms migrations when the operator accepts', function (): void {
    // Accepting the confirm triggers the migrate call; the in-memory testing
    // connection makes it harmless. The command must still exit cleanly.
    $this->artisan('chatom:install')
        ->expectsChoice('Primary key strategy?', 'uuid7', ['uuid7', 'ulid', 'bigint'])
        ->expectsConfirmation('Run migrations now?', 'yes')
        ->assertExitCode(0);
});

it('publishes the config when installing', function (): void {
    $this->artisan('chatom:install')
        ->expectsChoice('Primary key strategy?', 'bigint', ['uuid7', 'ulid', 'bigint'])
        ->expectsConfirmation('Run migrations now?', 'no')
        ->assertExitCode(0);

    expect(File::exists(config_path('chatom.php')))->toBeTrue();
});

it('prints the next-step embed guidance after install', function (): void {
    $this->artisan('chatom:install')
        ->expectsChoice('Primary key strategy?', 'uuid7', ['uuid7', 'ulid', 'bigint'])
        ->expectsConfirmation('Run migrations now?', 'no')
        ->expectsOutputToContain('php artisan chatom:make-space')
        ->assertExitCode(0);
});
