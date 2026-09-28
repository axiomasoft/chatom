<?php

declare(strict_types=1);

use Chatom\Spaces\Internal\Services\PanelMigrationGenerator;
use Chatom\Spaces\Panel;
use Chatom\Spaces\PanelRegistry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Schema;

/**
 * Exercises PanelMigrationGenerator end to end. Generation output is redirected
 * to a throwaway temp directory (NEVER the real packages/core/database/migrations)
 * via config('chatom.migrations.path'); the directory is wiped after every test.
 * The integration case loads a generated file and runs its up()/down() to prove
 * the thin generated migration really builds and tears down the prefixed schema
 * through the registry.
 */
beforeEach(function (): void {
    $this->genDir = sys_get_temp_dir().'/chatom_gen_'.uniqid('', true);

    config()->set('chatom.migrations.path', $this->genDir);
});

afterEach(function (): void {
    $files = new Filesystem;

    if ($files->isDirectory($this->genDir)) {
        $files->deleteDirectory($this->genDir);
    }
});

it('generates a timestamped migration file in the configured temp path', function (): void {
    $panel = (new Panel)->id('gen')->tablePrefix('genpanel');

    $path = (new PanelMigrationGenerator(new Filesystem))->generate($panel);

    expect($path)->toBeString()
        ->and(is_file($path))->toBeTrue()
        ->and(str_starts_with($path, $this->genDir))->toBeTrue()
        ->and(basename($path))->toMatch('/^\d{4}_\d{2}_\d{2}_\d{6}_create_genpanel_chat_tables\.php$/');
});

it('writes a syntactically valid PHP migration file', function (): void {
    $panel = (new Panel)->id('gen')->tablePrefix('genpanel');

    $path = (new PanelMigrationGenerator(new Filesystem))->generate($panel);

    // php -l proves the generated file parses without a fatal error.
    exec(escapeshellarg(PHP_BINARY).' -l '.escapeshellarg($path).' 2>&1', $output, $exitCode);

    expect($exitCode)->toBe(0, implode("\n", $output));

    // It must return an anonymous Migration instance with up()/down().
    $migration = require $path;

    expect($migration)->toBeInstanceOf(Migration::class)
        ->and(method_exists($migration, 'up'))->toBeTrue()
        ->and(method_exists($migration, 'down'))->toBeTrue();
});

it('substitutes the panel prefix into the generated filename', function (): void {
    $panel = (new Panel)->id('support')->tablePrefix('support_chat');

    $path = (new PanelMigrationGenerator(new Filesystem))->generate($panel);

    expect(basename($path))->toEndWith('_create_support_chat_chat_tables.php');
});

it('rejects a prefix-less default-style panel', function (): void {
    $panel = (new Panel)->id('default');

    expect(fn (): string => (new PanelMigrationGenerator(new Filesystem))->generate($panel))
        ->toThrow(InvalidArgumentException::class);
});

it('refuses to overwrite an existing migration without force', function (): void {
    $panel = (new Panel)->id('gen')->tablePrefix('genpanel');

    $generator = new PanelMigrationGenerator(new Filesystem);
    $generator->generate($panel);

    expect(fn (): string => $generator->generate($panel))
        ->toThrow(InvalidArgumentException::class);
});

it('overwrites an existing migration when force is passed', function (): void {
    $panel = (new Panel)->id('gen')->tablePrefix('genpanel');

    $generator = new PanelMigrationGenerator(new Filesystem);
    $generator->generate($panel);

    $path = $generator->generate($panel, force: true);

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

    $panel = (new Panel)->id('integ')->tablePrefix('integpanel');

    // Register the panel and bind the registry the generated file resolves from.
    $registry = new PanelRegistry;
    $registry->register($panel);
    app()->instance(PanelRegistry::class, $registry);

    $path = (new PanelMigrationGenerator(new Filesystem))->generate($panel);

    $migration = require $path;

    try {
        $migration->up();

        foreach ($entities as $entity) {
            expect(Schema::hasTable("integpanel_{$entity}"))->toBeTrue("missing integpanel_{$entity} after up()");
        }

        $migration->down();

        foreach ($entities as $entity) {
            expect(Schema::hasTable("integpanel_{$entity}"))->toBeFalse("integpanel_{$entity} survived down()");
        }
    } finally {
        // Guard against a half-applied schema leaking into other tests.
        foreach (array_reverse($entities) as $entity) {
            Schema::dropIfExists("integpanel_{$entity}");
        }
    }
});
