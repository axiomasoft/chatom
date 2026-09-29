<?php

declare(strict_types=1);

use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Spaces\Space;

/*
|--------------------------------------------------------------------------
| Space::pipeline() / pipelineOverride() — full base-pipeline replacement VO
|--------------------------------------------------------------------------
*/

it('returns the same instance from the pipeline and settings fluent setters', function (string $method, array $args): void {
    $space = new Space;

    expect($space->{$method}(...$args))->toBe($space);
})->with([
    'pipeline' => ['pipeline', [['App\\Pipes\\One']]],
    'setting' => ['setting', ['messages.max_length', 10]],
    'settings' => ['settings', [['messages.max_length' => 10]]],
]);

it('returns null from pipelineOverride() when no pipeline override is set', function (): void {
    expect((new Space)->pipelineOverride())->toBeNull();
});

it('round-trips the configured pipeline list through pipelineOverride()', function (): void {
    $pipes = ['App\\Pipes\\First', 'App\\Pipes\\Second'];

    expect((new Space)->pipeline($pipes)->pipelineOverride())->toBe($pipes);
});

it('treats an empty pipeline() list as an explicit override, not "unset"', function (): void {
    // An empty array is distinct from null: it is a deliberate "replace the base
    // pipeline with nothing", so pipelineOverride() must return [] (not null).
    expect((new Space)->pipeline([])->pipelineOverride())->toBe([]);
});

/*
|--------------------------------------------------------------------------
| Space::setting() / settings() / settingValue() — per-space settings layer
|--------------------------------------------------------------------------
*/

it('returns the space value for a key set via setting()', function (): void {
    $space = (new Space)->setting('messages.max_length', 10);

    expect($space->settingValue('messages.max_length'))->toBe(10);
});

it('falls back to the global chatom config when the space has no override', function (): void {
    // No space override for messages.max_length => the global config default wins.
    expect((new Space)->settingValue('messages.max_length'))->toBe(4000)
        ->and((new Space)->settingValue('messages.max_length'))->toBe(config('chatom.messages.max_length'));
});

it('falls back to the passed default when neither space nor config has the key', function (): void {
    // A key absent from both the space AND chatom.* config => the explicit default.
    expect((new Space)->settingValue('totally.unknown.key', 'fallback'))->toBe('fallback');
});

it('returns null from settingValue() when nothing resolves and no default is given', function (): void {
    expect((new Space)->settingValue('totally.unknown.key'))->toBeNull();
});

it('lets a space setting win over the global config value', function (): void {
    ChatomConfig::set('chatom.messages.max_length', 4000);

    $space = (new Space)->setting('messages.max_length', 25);

    expect($space->settingValue('messages.max_length'))->toBe(25);
});

it('merges multiple keys via settings() and keeps both readable', function (): void {
    $space = (new Space)->settings([
        'messages.max_length' => 50,
        'slow_mode' => 7,
    ]);

    expect($space->settingValue('messages.max_length'))->toBe(50)
        ->and($space->settingValue('slow_mode'))->toBe(7);
});

it('merges settings() on top of earlier setting()/settings() calls without dropping prior keys', function (): void {
    $space = (new Space)
        ->setting('messages.max_length', 50)
        ->settings(['slow_mode' => 7]);

    expect($space->settingValue('messages.max_length'))->toBe(50)
        ->and($space->settingValue('slow_mode'))->toBe(7);
});

it('lets a later settings() merge override an earlier key value', function (): void {
    $space = (new Space)
        ->setting('messages.max_length', 50)
        ->settings(['messages.max_length' => 99]);

    expect($space->settingValue('messages.max_length'))->toBe(99);
});

it('resolves an array setting value (e.g. attachments.max_size) through settingValue()', function (): void {
    $space = (new Space)->setting('attachments.max_size', ['default' => 1024]);

    expect($space->settingValue('attachments.max_size'))->toBe(['default' => 1024]);
});
