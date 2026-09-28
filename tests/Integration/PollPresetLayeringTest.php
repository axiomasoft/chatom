<?php

declare(strict_types=1);

use Chatom\Documents\ExtensionRegistry;
use Chatom\Poll\PollServiceProvider;

it('pushes the poll definition into chatom.extensions config without clobbering presets', function (): void {
    // The provider PUSHED chatom.poll into the config map (the cache-safe path). The
    // slug itself contains a dot, so it is a LITERAL array key — read it directly, not
    // through config() dot-notation traversal (which would descend into chatom->poll).
    $extensions = config('chatom.extensions');

    expect($extensions)->toHaveKey('chatom.poll')
        ->and($extensions['chatom.poll'])->toBe(PollServiceProvider::definition());

    // Config layering is preserved: the two in-core render-only presets still resolve.
    $registry = app(ExtensionRegistry::class);

    expect($registry->has('chatom.image'))->toBeTrue()
        ->and($registry->has('chatom.link-card'))->toBeTrue()
        ->and($registry->get('chatom.image')->interactive)->toBeFalse()
        ->and($registry->get('chatom.link-card')->interactive)->toBeFalse();
});
