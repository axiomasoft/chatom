<?php

declare(strict_types=1);

use Chatom\Forum\Exceptions\ForumPanelMisconfiguredException;
use Chatom\Forum\Panels\ForumPanelProvider;
use Chatom\Panels\Panel;

/**
 * Pins the config-honesty fail-fast (F4): config('chatom-forum.panel') is the SINGLE source
 * for the forum's own panel name, and the one value it must NEVER carry is 'default'.
 * The forum runs on its OWN chatom panel so its channels/messages/members stay isolated
 * from the default chat messenger; pointing it at the shared 'default' panel is an
 * unsupported v1 scenario. ForumPanelProvider::panel() reads config at call time and
 * REFUSES that value up front with ForumPanelMisconfiguredException — rather than
 * silently registering on top of (and clobbering) the core default panel, which would
 * only surface much later as an opaque UnknownPanelException at first use.
 *
 * Pure unit-style: config() is read inside panel(), so no PanelRegistry rebuild is
 * needed — set the config, instantiate the provider, hand it a fresh Panel.
 */
it('throws fail-fast when config points the forum at the default panel', function (): void {
    config()->set('chatom-forum.panel', 'default');

    expect(fn (): Panel => (new ForumPanelProvider)->panel(new Panel))
        ->toThrow(ForumPanelMisconfiguredException::class);
});

it('does NOT clobber the default panel when misconfigured — it refuses outright', function (): void {
    config()->set('chatom-forum.panel', 'default');

    // The provider never returns a Panel for 'default'; it raises before any id()/tables()
    // mapping could shadow the core default panel. The message names the offending key so
    // a host app can fix it from the exception alone.
    try {
        (new ForumPanelProvider)->panel(new Panel);

        $this->fail('Expected ForumPanelMisconfiguredException for forum.panel=default, none thrown.');
    } catch (ForumPanelMisconfiguredException $e) {
        expect($e->getMessage())
            ->toContain("config('chatom-forum.panel')")
            ->toContain('default');
    }
});

it('builds a valid panel for any dedicated (non-default) config name', function (): void {
    // The guard is targeted at exactly 'default' — any other dedicated name flows
    // through and produces the forum panel mapped to that name's tables.
    config()->set('chatom-forum.panel', 'forum');

    $panel = (new ForumPanelProvider)->panel(new Panel);

    expect($panel)->toBeInstanceOf(Panel::class)
        ->and($panel->getId())->toBe('forum')
        ->and($panel->table('messages'))->toBe('forum_messages');
});
