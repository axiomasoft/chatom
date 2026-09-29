<?php

declare(strict_types=1);

use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Forum\Exceptions\ForumSpaceMisconfiguredException;
use Chatom\Forum\ForumSpaceProvider;
use Chatom\Spaces\Space;

/**
 * Pins the config-honesty fail-fast (F4): config('chatom-forum.space') is the SINGLE source
 * for the forum's own space name, and the one value it must NEVER carry is 'default'.
 * The forum runs on its OWN chatom space so its channels/messages/members stay isolated
 * from the default chat messenger; pointing it at the shared 'default' space is an
 * unsupported v1 scenario. ForumSpaceProvider::space() reads config at call time and
 * REFUSES that value up front with ForumSpaceMisconfiguredException — rather than
 * silently registering on top of (and clobbering) the core default space, which would
 * only surface much later as an opaque UnknownSpaceException at first use.
 *
 * Pure unit-style: config() is read inside space(), so no SpaceRegistry rebuild is
 * needed — set the config, instantiate the provider, hand it a fresh Space.
 */
it('throws fail-fast when config points the forum at the default space', function (): void {
    ChatomConfig::set('chatom-forum.space', 'default');

    expect(fn (): Space => (new ForumSpaceProvider)->space(new Space))
        ->toThrow(ForumSpaceMisconfiguredException::class);
});

it('does NOT clobber the default space when misconfigured — it refuses outright', function (): void {
    ChatomConfig::set('chatom-forum.space', 'default');

    // The provider never returns a Space for 'default'; it raises before any id()/tables()
    // mapping could shadow the core default space. The message names the offending key so
    // a host app can fix it from the exception alone.
    try {
        (new ForumSpaceProvider)->space(new Space);

        $this->fail('Expected ForumSpaceMisconfiguredException for forum.space=default, none thrown.');
    } catch (ForumSpaceMisconfiguredException $e) {
        expect($e->getMessage())
            ->toContain("config('chatom-forum.space')")
            ->toContain('default');
    }
});

it('builds a valid space for any dedicated (non-default) config name', function (): void {
    // The guard is targeted at exactly 'default' — any other dedicated name flows
    // through and produces the forum space mapped to that name's tables.
    ChatomConfig::set('chatom-forum.space', 'forum');

    $space = (new ForumSpaceProvider)->space(new Space);

    expect($space)->toBeInstanceOf(Space::class)
        ->and($space->getId())->toBe('forum')
        ->and($space->table('messages'))->toBe('forum_messages');
});
