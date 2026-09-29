<?php

declare(strict_types=1);

use Chatom\Configuration\Internal\Services\DefinitionsLoader;
use Illuminate\Support\ServiceProvider;

afterEach(function (): void {
    if (app()->bound(DefinitionsLoader::class)) {
        app(DefinitionsLoader::class)->cache()->clear();
    }
});

it('registers the compiled definitions command with framework optimize', function (): void {
    expect(ServiceProvider::$optimizeCommands['chatom'] ?? null)->toBe('chatom:optimize');
    $this->artisan('chatom:optimize')->assertExitCode(0);
});

it('reports invalid configuration as a failed optimize command', function (): void {
    // Raw repository writes intentionally exercise the command diagnostics without resetting definitions.
    $repository = app('config');
    $repository->set('chatom.unsafe.allow_in_production', 'maybe');
    $this->artisan('chatom:optimize')
        ->expectsOutputToContain('chatom.unsafe.allow_in_production: must be a boolean')
        ->assertExitCode(1);
});
