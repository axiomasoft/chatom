<?php

declare(strict_types=1);

use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Configuration\Internal\Settings\UnsafeSettings;
use Chatom\Configuration\Testing\ChatomConfig;

it('rebuilds typed settings after a test overrides configuration', function (): void {
    expect(app(UnsafeSettings::class)->allowInProduction)->toBeFalse();
    ChatomConfig::set('chatom.unsafe.allow_in_production', true);
    expect(app(UnsafeSettings::class)->allowInProduction)->toBeTrue();
    ChatomConfig::override(['chatom.unsafe.allow_in_production' => false]);
    expect(app(UnsafeSettings::class)->allowInProduction)->toBeFalse();
});

it('reports invalid overrides on the next resolution', function (): void {
    ChatomConfig::set('chatom.unsafe.allow_in_production', 'maybe');

    try {
        expect(static fn () => app(UnsafeSettings::class))
            ->toThrow(InvalidConfigurationException::class, 'chatom.unsafe.allow_in_production: must be a boolean');
    } finally {
        // The Testbench teardown resolves the definitions again, so the invalid override must not outlive the test.
        ChatomConfig::set('chatom.unsafe.allow_in_production', false);
    }
});
