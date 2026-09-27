<?php

declare(strict_types=1);

use Chatom\Forum\ForumServiceProvider;
use Chatom\Forum\Panels\ForumPanelProvider;
use Chatom\Panels\DefaultChatPanel;
use Chatom\Support\Config;

/*
|--------------------------------------------------------------------------
| Support\Config — typed accessors over the real chatom config tree
|--------------------------------------------------------------------------
| Values assert against the shipped config/chatom.php defaults so the
| accessors stay the single owner of every config key name.
*/

it('exposes only the forum companion type on the channel-types override map', function (): void {
    // The built-in messaging/team/support presets are the typed source of truth
    // in Chatom\Support\ChannelTypePresets; this raw config map is the override/
    // extend surface, resolved into ChannelTypeRegistry. CORE ships it empty —
    // the only entry here is forum_topic, pushed by the axiomasoft/chatom-forum companion
    // registered in the shared TestCase (an installed companion legitimately
    // extends this surface, exactly as axiomasoft/chatom-poll extends chatom.extensions).
    expect(Config::channelTypes())->toBe([
        ForumServiceProvider::TYPE => ForumServiceProvider::definition(),
    ]);
});

it('reads the configured presence driver name', function (): void {
    expect(Config::driver('presence'))->toBe('cache');
});

it('reads the heartbeat presence TTL', function (): void {
    expect(Config::presenceTtl('heartbeat'))->toBe(30);
});

it('reads the typing presence TTL', function (): void {
    expect(Config::presenceTtl('typing'))->toBe(5);
});

it('reads the default pagination page size', function (): void {
    expect(Config::paginationDefault())->toBe(50);
});

it('reads the max pagination page size', function (): void {
    expect(Config::paginationMax())->toBe(100);
});

it('reads the API route prefix', function (): void {
    expect(Config::routePrefix())->toBe('api/v1/chatom');
});

it('includes the api middleware in the route stack', function (): void {
    expect(Config::routeMiddleware())->toContain('api');
});

it('returns an empty pipeline for an unconfigured action', function (): void {
    expect(Config::pipeline('send'))->toBe([]);
});

it('reads the default content document node ceiling', function (): void {
    expect(Config::messagesMaxNodes())->toBe(5000);
});

it('reads the default content document byte ceiling', function (): void {
    expect(Config::messagesMaxContentBytes())->toBe(65536);
});

it('lets the node ceiling be overridden and 0-disabled via config', function (): void {
    config()->set('chatom.messages.max_nodes', 42);
    expect(Config::messagesMaxNodes())->toBe(42);

    config()->set('chatom.messages.max_nodes', 0);
    expect(Config::messagesMaxNodes())->toBe(0);
});

it('lets the byte ceiling be overridden and 0-disabled via config', function (): void {
    config()->set('chatom.messages.max_content_bytes', 4096);
    expect(Config::messagesMaxContentBytes())->toBe(4096);

    config()->set('chatom.messages.max_content_bytes', 0);
    expect(Config::messagesMaxContentBytes())->toBe(0);
});

it('exposes only the forum companion panel on the panels list', function (): void {
    // CORE ships chatom.panels empty — the only entry here is the forum panel
    // provider, pushed by the axiomasoft/chatom-forum companion registered in the shared
    // TestCase (an installed companion legitimately extends this surface, exactly
    // as it extends chatom.channel_types and axiomasoft/chatom-poll extends chatom.extensions).
    expect(Config::panels())->toBe([
        ForumPanelProvider::class,
    ]);
});

it('returns the default-panel provider FQCN', function (): void {
    expect(Config::defaultPanel())->toBe(DefaultChatPanel::class);
});
