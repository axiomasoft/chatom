<?php

declare(strict_types=1);

use Chatom\Spaces\Panel;

/*
|--------------------------------------------------------------------------
| Panel::pipeline() / pipelineOverride() — full base-pipeline replacement VO
|--------------------------------------------------------------------------
*/

it('returns the same instance from the pipeline and settings fluent setters', function (string $method, array $args): void {
    $panel = new Panel;

    expect($panel->{$method}(...$args))->toBe($panel);
})->with([
    'pipeline' => ['pipeline', [['App\\Pipes\\One']]],
    'setting' => ['setting', ['messages.max_length', 10]],
    'settings' => ['settings', [['messages.max_length' => 10]]],
]);

it('returns null from pipelineOverride() when no pipeline override is set', function (): void {
    expect((new Panel)->pipelineOverride())->toBeNull();
});

it('round-trips the configured pipeline list through pipelineOverride()', function (): void {
    $pipes = ['App\\Pipes\\First', 'App\\Pipes\\Second'];

    expect((new Panel)->pipeline($pipes)->pipelineOverride())->toBe($pipes);
});

it('treats an empty pipeline() list as an explicit override, not "unset"', function (): void {
    // An empty array is distinct from null: it is a deliberate "replace the base
    // pipeline with nothing", so pipelineOverride() must return [] (not null).
    expect((new Panel)->pipeline([])->pipelineOverride())->toBe([]);
});

/*
|--------------------------------------------------------------------------
| Panel::setting() / settings() / settingValue() — per-panel settings layer
|--------------------------------------------------------------------------
*/

it('returns the panel value for a key set via setting()', function (): void {
    $panel = (new Panel)->setting('messages.max_length', 10);

    expect($panel->settingValue('messages.max_length'))->toBe(10);
});

it('falls back to the global chatom config when the panel has no override', function (): void {
    // No panel override for messages.max_length => the global config default wins.
    expect((new Panel)->settingValue('messages.max_length'))->toBe(4000)
        ->and((new Panel)->settingValue('messages.max_length'))->toBe(config('chatom.messages.max_length'));
});

it('falls back to the passed default when neither panel nor config has the key', function (): void {
    // A key absent from both the panel AND chatom.* config => the explicit default.
    expect((new Panel)->settingValue('totally.unknown.key', 'fallback'))->toBe('fallback');
});

it('returns null from settingValue() when nothing resolves and no default is given', function (): void {
    expect((new Panel)->settingValue('totally.unknown.key'))->toBeNull();
});

it('lets a panel setting win over the global config value', function (): void {
    config()->set('chatom.messages.max_length', 4000);

    $panel = (new Panel)->setting('messages.max_length', 25);

    expect($panel->settingValue('messages.max_length'))->toBe(25);
});

it('merges multiple keys via settings() and keeps both readable', function (): void {
    $panel = (new Panel)->settings([
        'messages.max_length' => 50,
        'slow_mode' => 7,
    ]);

    expect($panel->settingValue('messages.max_length'))->toBe(50)
        ->and($panel->settingValue('slow_mode'))->toBe(7);
});

it('merges settings() on top of earlier setting()/settings() calls without dropping prior keys', function (): void {
    $panel = (new Panel)
        ->setting('messages.max_length', 50)
        ->settings(['slow_mode' => 7]);

    expect($panel->settingValue('messages.max_length'))->toBe(50)
        ->and($panel->settingValue('slow_mode'))->toBe(7);
});

it('lets a later settings() merge override an earlier key value', function (): void {
    $panel = (new Panel)
        ->setting('messages.max_length', 50)
        ->settings(['messages.max_length' => 99]);

    expect($panel->settingValue('messages.max_length'))->toBe(99);
});

it('resolves an array setting value (e.g. attachments.max_size) through settingValue()', function (): void {
    $panel = (new Panel)->setting('attachments.max_size', ['default' => 1024]);

    expect($panel->settingValue('attachments.max_size'))->toBe(['default' => 1024]);
});
