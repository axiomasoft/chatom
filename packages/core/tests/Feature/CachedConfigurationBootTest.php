<?php

declare(strict_types=1);

use Chatom\Channels\ChannelTypeRegistry;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Documents\ExtensionRegistry;
use Chatom\Spaces\Internal\SpaceRegistry;

it('resolves the same compiled digest after forgetting container singletons', function (): void {
    $first = app(RuntimeDefinitions::class);

    expect($first->digest)->toMatch('/^[a-f0-9]{64}$/')
        ->and(app(SpaceRegistry::class))->toBe($first->spaces);

    app()->forgetInstance(RuntimeDefinitions::class);
    app()->forgetInstance(SpaceRegistry::class);
    app()->forgetInstance(ChannelTypeRegistry::class);
    app()->forgetInstance(ExtensionRegistry::class);

    $second = app(RuntimeDefinitions::class);

    expect($second->digest)->toBe($first->digest)
        ->and($second)->not->toBe($first)
        ->and($second->spaces->default()->table('messages'))->toBe('chatom_messages');
});

it('boots the compiled snapshot before the first container consumer runs', function (): void {
    expect(app()->bound(RuntimeDefinitions::class))->toBeTrue()
        ->and(app(RuntimeDefinitions::class)->spaces->has('default'))->toBeTrue();
});
