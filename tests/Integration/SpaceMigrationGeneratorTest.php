<?php

declare(strict_types=1);

use Chatom\Configuration\Internal\Settings\MigrationSettings;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Spaces\Internal\Services\SpaceMigrationGenerator;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Schema;

/**
 * Exercises SpaceMigrationGenerator end to end. Generation output is redirected
 * to a throwaway temp directory (NEVER the real packages/core/database/migrations)
 * via config('chatom.migrations.path'); the directory is wiped after every test.
 * The integration case loads a generated file and runs its up()/down() to prove
 * the thin generated migration really builds and tears down the prefixed schema
 * through the registry.
 */
beforeEach(function (): void {
    $this->genDir = sys_get_temp_dir().'/chatom_gen_'.uniqid('', true);

    ChatomConfig::set('chatom.migrations.path', $this->genDir);
});

afterEach(function (): void {
    $files = new Filesystem;

    if ($files->isDirectory($this->genDir)) {
        $files->deleteDirectory($this->genDir);
    }
});

it('generates a timestamped migration file in the configured temp path', function (): void {
    $space = (new Space)->id('gen')->tablePrefix('genspace');

    $path = (new SpaceMigrationGenerator(files: new Filesystem, migrations: app(MigrationSettings::class)))->generate($space);

    expect($path)->toBeString()
        ->and(is_file($path))->toBeTrue()
        ->and(str_starts_with($path, $this->genDir))->toBeTrue()
        ->and(basename($path))->toMatch('/^\d{4}_\d{2}_\d{2}_\d{6}_create_genspace_chat_tables\.php$/');
});

it('writes a syntactically valid PHP migration file', function (): void {
    $space = (new Space)->id('gen')->tablePrefix('genspace');

    $path = (new SpaceMigrationGenerator(files: new Filesystem, migrations: app(MigrationSettings::class)))->generate($space);

    // php -l proves the generated file parses without a fatal error.
    exec(escapeshellarg(PHP_BINARY).' -l '.escapeshellarg($path).' 2>&1', $output, $exitCode);

    expect($exitCode)->toBe(0, implode("\n", $output));

    // It must return an anonymous Migration instance with up()/down().
    $migration = require $path;

    expect($migration)->toBeInstanceOf(Migration::class)
        ->and(method_exists($migration, 'up'))->toBeTrue()
        ->and(method_exists($migration, 'down'))->toBeTrue();
});

it('substitutes the space prefix into the generated filename', function (): void {
    $space = (new Space)->id('support')->tablePrefix('support_chat');

    $path = (new SpaceMigrationGenerator(files: new Filesystem, migrations: app(MigrationSettings::class)))->generate($space);

    expect(basename($path))->toEndWith('_create_support_chat_chat_tables.php');
});

it('rejects a prefix-less default-style space', function (): void {
    $space = (new Space)->id('default');

    expect(fn (): string => (new SpaceMigrationGenerator(files: new Filesystem, migrations: app(MigrationSettings::class)))->generate($space))
        ->toThrow(InvalidArgumentException::class);
});

it('refuses to overwrite an existing migration without force', function (): void {
    $space = (new Space)->id('gen')->tablePrefix('genspace');

    $generator = new SpaceMigrationGenerator(files: new Filesystem, migrations: app(MigrationSettings::class));
    $generator->generate($space);

    expect(fn (): string => $generator->generate($space))
        ->toThrow(InvalidArgumentException::class);
});

it('overwrites an existing migration when force is passed', function (): void {
    $space = (new Space)->id('gen')->tablePrefix('genspace');

    $generator = new SpaceMigrationGenerator(files: new Filesystem, migrations: app(MigrationSettings::class));
    $generator->generate($space);

    $path = $generator->generate($space, force: true);

    expect(is_file($path))->toBeTrue();
});

it('builds and tears down the prefixed schema through the loaded generated migration', function (): void {
    $entities = [
        'channels',
        'members',
        'messages',
        'reactions',
        'attachments',
        'pins',
        'mentions',
        'receipts',
    ];

    $space = (new Space)->id('integ')->tablePrefix('integspace');

    // Register the space and bind the registry the generated file resolves from.
    $registry = new SpaceRegistry;
    $registry = spaceRegistryFixture($registry, $space);
    app()->instance(SpaceRegistry::class, $registry);

    $path = (new SpaceMigrationGenerator(files: new Filesystem, migrations: app(MigrationSettings::class)))->generate($space);

    $migration = require $path;

    try {
        $migration->up();

        foreach ($entities as $entity) {
            expect(Schema::hasTable("integspace_{$entity}"))->toBeTrue("missing integspace_{$entity} after up()");
        }

        $migration->down();

        foreach ($entities as $entity) {
            expect(Schema::hasTable("integspace_{$entity}"))->toBeFalse("integspace_{$entity} survived down()");
        }
    } finally {
        // Guard against a half-applied schema leaking into other tests.
        foreach (array_reverse($entities) as $entity) {
            Schema::dropIfExists("integspace_{$entity}");
        }
    }
});
