<?php

declare(strict_types=1);

use Chatom\Configuration\Internal\Services\DefinitionsLoader;
use Chatom\Configuration\Internal\Services\DefinitionsReset;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Internal\Settings\UnsafeSettings;
use Chatom\Configuration\Testing\ChatomConfig;

afterEach(function (): void {
    app(DefinitionsLoader::class)->cache()->clear();
});

it('resolves one definitions generation and recompiles the same digest without a cache', function (): void {
    $first = app(RuntimeDefinitions::class);
    expect(app(RuntimeDefinitions::class))->toBe($first);
    app(DefinitionsReset::class)->reset();
    expect(app(RuntimeDefinitions::class))->not->toBe($first)->and(app(RuntimeDefinitions::class)->digest)->toBe($first->digest);
});

it('hydrates the entire runtime graph losslessly from the optimized cache', function (): void {
    $first = app(RuntimeDefinitions::class);
    $this->artisan('chatom:optimize')->assertExitCode(0);
    $loader = app(DefinitionsLoader::class);
    expect(is_file($loader->cache()->path()))->toBeTrue();
    $data = require $loader->cache()->path();
    expect($loader->cache()->read($data['fingerprint']))->toEqual($first);
    app(DefinitionsReset::class)->reset();
    expect(app(RuntimeDefinitions::class))->toEqual($first)
        ->and(app(RuntimeDefinitions::class)->spaces->default()->isFrozen())->toBeTrue();
});

it('ignores a cache when live configuration changes and clears it on command', function (): void {
    $this->artisan('chatom:optimize')->assertExitCode(0);
    $path = app(DefinitionsLoader::class)->cache()->path();
    $before = require $path;
    ChatomConfig::set('chatom.unsafe.allow_in_production', true);
    expect(app(UnsafeSettings::class)->allowInProduction)->toBeTrue();
    $this->artisan('chatom:optimize')->assertExitCode(0);
    $after = require $path;
    expect($after['fingerprint'])->not->toBe($before['fingerprint']);
    $this->artisan('chatom:clear')->assertExitCode(0);
    expect(is_file($path))->toBeFalse();
});
