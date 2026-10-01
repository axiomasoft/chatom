<?php

declare(strict_types=1);

use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Schema\Internal\Console\MigrationJournal;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Data\SchemaPaths;
use Chatom\Schema\Internal\Services\SchemaStepRunner;

it('binds the schema executor services from the runtime definitions', function (): void {
    expect(app(CompiledSchema::class))->toBe(app(RuntimeDefinitions::class)->compiledSchema)
        ->and(app(SchemaStepRunner::class))->toBeInstanceOf(SchemaStepRunner::class)
        ->and(app(MigrationJournal::class))->toBeInstanceOf(MigrationJournal::class);
});

it('rebuilds the executor services per resolution, not as singletons', function (): void {
    $this->app->forgetInstance(SchemaPaths::class);

    expect(app(SchemaStepRunner::class))->not->toBe(app(SchemaStepRunner::class))
        ->and(app(SchemaPaths::class))->not->toBe(app(SchemaPaths::class));
});

it('places the space migrations under database/migrations/chatom unless configured', function (): void {
    $this->app->forgetInstance(SchemaPaths::class);

    expect(app(SchemaPaths::class)->spaceMigrations)->toBe($this->app->databasePath('migrations/chatom'));
});

it('registers both schema commands', function (): void {
    $commands = array_keys(Artisan::all());

    expect($commands)->toContain('chatom:schema:sync')->toContain('chatom:schema:status');
});
