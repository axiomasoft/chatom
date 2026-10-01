<?php

declare(strict_types=1);

use Chatom\Channels\ChannelTypeRegistry;
use Chatom\Configuration\Data\PaginationLimits;
use Chatom\Configuration\Data\RouteSettings;
use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Configuration\Internal\Settings\MessageLimits;
use Chatom\Configuration\Internal\Settings\PresenceSettings;
use Chatom\Configuration\Internal\Settings\SpaceProviders;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Forum\ForumServiceProvider;
use Chatom\Forum\ForumSpaceProvider;
use Chatom\Spaces\Internal\DefaultSpaceProvider;

/*
|--------------------------------------------------------------------------
| Support\Config — typed accessors over the real chatom config tree
|--------------------------------------------------------------------------
| Values assert against the shipped config/chatom.php defaults so the
| accessors stay the single owner of every config key name.
*/

it('adds the forum companion type to the compiled core presets', function (): void {
    // The built-in messaging/team/support presets are the typed source of truth
    // in Chatom\Channels\Internal\ChannelTypePresets; this raw config map is the override/
    // extend surface, resolved into ChannelTypeRegistry. CORE ships it empty —
    // the only entry here is forum_topic, pushed by the axiomasoft/chatom-forum companion
    // registered in the shared TestCase (an installed companion legitimately
    // extends this surface, exactly as axiomasoft/chatom-poll extends chatom.nodes).
    expect(app(ChannelTypeRegistry::class)->get(ForumServiceProvider::TYPE))
        ->toEqual(channelTypeFixture(ForumServiceProvider::definition()));
});

it('reads the heartbeat presence TTL', function (): void {
    expect(app(PresenceSettings::class)->heartbeatTtl)->toBe(30);
});

it('reads the typing presence TTL', function (): void {
    expect(app(PresenceSettings::class)->typingTtl)->toBe(5);
});

it('reads the default pagination page size', function (): void {
    expect(app(PaginationLimits::class)->defaultLimit)->toBe(50);
});

it('reads the max pagination page size', function (): void {
    expect(app(PaginationLimits::class)->maxLimit)->toBe(100);
});

it('reads the API route prefix', function (): void {
    expect(app(RouteSettings::class)->prefix)->toBe('api/v1/chatom');
});

it('includes the api middleware in the route stack', function (): void {
    expect(app(RouteSettings::class)->middleware)->toContain('api');
});

it('reads the default message-document node ceiling', function (): void {
    expect(app(MessageLimits::class)->maxNodes)->toBe(5000);
});

it('reads the default message-document byte ceiling', function (): void {
    expect(app(MessageLimits::class)->maxContentBytes)->toBe(65536);
});

afterEach(function (): void {
    // The Testbench teardown resolves the definitions again, so the invalid overrides must not outlive a test.
    ChatomConfig::set('chatom.messages.max_nodes', 5000);
    ChatomConfig::set('chatom.messages.max_content_bytes', 65536);
});

it('allows a bounded node ceiling override and rejects zero', function (): void {
    ChatomConfig::set('chatom.messages.max_nodes', 42);
    expect(app(MessageLimits::class)->maxNodes)->toBe(42);

    ChatomConfig::set('chatom.messages.max_nodes', 0);
    expect(fn () => app(MessageLimits::class))->toThrow(InvalidConfigurationException::class);
});

it('allows a bounded byte ceiling override and rejects zero', function (): void {
    ChatomConfig::set('chatom.messages.max_content_bytes', 4096);
    expect(app(MessageLimits::class)->maxContentBytes)->toBe(4096);

    ChatomConfig::set('chatom.messages.max_content_bytes', 0);
    expect(fn () => app(MessageLimits::class))->toThrow(InvalidConfigurationException::class);
});

it('exposes only the forum companion space on the spaces list', function (): void {
    // CORE ships chatom.spaces empty — the only entry here is the forum space
    // provider, pushed by the axiomasoft/chatom-forum companion registered in the shared
    // TestCase (an installed companion legitimately extends this surface, exactly
    // as it extends chatom.channel_types and axiomasoft/chatom-poll extends chatom.nodes).
    expect(app(SpaceProviders::class)->providers)->toBe([
        ForumSpaceProvider::class,
    ]);
});

it('returns the default-space provider FQCN', function (): void {
    expect(app(SpaceProviders::class)->default)->toBe(DefaultSpaceProvider::class);
});
