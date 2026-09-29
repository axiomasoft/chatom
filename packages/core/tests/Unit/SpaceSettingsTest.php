<?php

declare(strict_types=1);

use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Spaces\Space;

it('returns the same instance from settings fluent setters', function (string $method, array $args): void {
    $space = new Space;
    expect($space->{$method}(...$args))->toBe($space);
})->with([
    'setting' => ['setting', ['messages.max_length', 10]],
    'settings' => ['settings', [['messages.max_length' => 10]]],
]);

it('returns the space value for a key set via setting()', function (): void {
    $space = (new Space)->setting('messages.max_length', 10);

    expect($space->settingValue('messages.max_length'))->toBe(10);
});

it('returns null rather than reading global config when no override is set', function (): void {
    expect((new Space)->settingValue('messages.max_length'))->toBeNull();
});

it('allows callers to choose a typed fallback for an absent override', function (): void {
    expect((new Space)->settingValue('totally.unknown.key') ?? 'fallback')->toBe('fallback');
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
