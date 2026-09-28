<?php

declare(strict_types=1);

use Chatom\Channels\ChannelTypeRegistry;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Documents\ExtensionRegistry;
use Chatom\Spaces\PanelRegistry;

it('resolves the same compiled digest after forgetting container singletons', function (): void {
    $first = app(RuntimeDefinitions::class);

    expect($first->digest)->toMatch('/^[a-f0-9]{64}$/')
        ->and(app(PanelRegistry::class))->toBe($first->panels);

    app()->forgetInstance(RuntimeDefinitions::class);
    app()->forgetInstance(PanelRegistry::class);
    app()->forgetInstance(ChannelTypeRegistry::class);
    app()->forgetInstance(ExtensionRegistry::class);

    $second = app(RuntimeDefinitions::class);

    expect($second->digest)->toBe($first->digest)
        ->and($second)->not->toBe($first)
        ->and($second->panels->default()->table('messages'))->toBe('chatom_messages');
});

it('boots the compiled snapshot before the first container consumer runs', function (): void {
    expect(app()->bound(RuntimeDefinitions::class))->toBeTrue()
        ->and(app(RuntimeDefinitions::class)->panels->has('default'))->toBeTrue();
});
