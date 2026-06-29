<?php

declare(strict_types=1);

use Chatom\Panels\DefaultChatPanel;
use Chatom\Support\Config;

/*
|--------------------------------------------------------------------------
| Support\Config — typed accessors over the real chatom config tree
|--------------------------------------------------------------------------
| Values assert against the shipped config/chatom.php defaults so the
| accessors stay the single owner of every config key name.
*/

it('returns an empty channel-types override map by default', function (): void {
    // The built-in messaging/team/support presets are the typed source of truth
    // in Chatom\ChannelTypes\ChannelTypePresets; this raw config map is the (empty by
    // default) override/extend surface, resolved into ChannelTypeRegistry.
    expect(Config::channelTypes())->toBe([]);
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

it('returns an empty panel list by default', function (): void {
    expect(Config::panels())->toBe([]);
});

it('returns the default-panel provider FQCN', function (): void {
    expect(Config::defaultPanel())->toBe(DefaultChatPanel::class);
});
