<?php

declare(strict_types=1);

use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Tests\Fixtures\Spaces\ValidatingSpace;

/**
 * ChatSpaceProvider::validate() (PLAN3.P08.4, D09): a provider sees every compiled space once definitions compile and
 * can refuse the set — the barrier the forum needed for FORUM_MULTIPLE_CONTEXTS, which no single-space hook could carry.
 */
beforeEach(function (): void {
    ValidatingSpace::reset();
});

afterEach(function (): void {
    // The Testbench teardown compiles the definitions again: leave it a valid space set.
    ValidatingSpace::reset();
    ChatomConfig::set('chatom.spaces', []);
});

it('hands every compiled space to each provider once the definitions compile', function (): void {
    ChatomConfig::set('chatom.spaces', [ValidatingSpace::class]);

    $spaces = array_keys(app(RuntimeDefinitions::class)->spaces->all());
    sort($spaces);

    expect($spaces)->toContain('default', 'forum', 'validating')
        ->and(ValidatingSpace::$calls)->toBe([$spaces]);
});

it('refuses the whole definition set when a provider rejects the compiled spaces', function (): void {
    ValidatingSpace::$refuseWhenSeen = 'forum';
    ChatomConfig::set('chatom.spaces', [ValidatingSpace::class]);

    expect(fn () => app(RuntimeDefinitions::class))
        ->toThrow(InvalidConfigurationException::class, 'Space [validating] refuses a set with [forum].');
});

it('does nothing for a provider that keeps the default hook', function (): void {
    expect(app(RuntimeDefinitions::class)->spaces->has('default'))->toBeTrue();
});
