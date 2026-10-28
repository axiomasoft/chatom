<?php

declare(strict_types=1);

use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Configuration\Internal\Services\DefinitionsLoader;
use Chatom\Forum\Internal\Settings\ForumHttpSettings;

pest()->group('database-free');

it('requires the core HTTP adapter for standard Forum UI', function (): void {
    expect(fn () => app(DefinitionsLoader::class)->compileWith(['chatom.route.core_enabled' => false]))
        ->toThrow(InvalidConfigurationException::class, 'HTTP_ENDPOINT_DEPENDENCY chatom.forum chatom.forum.api requires chatom.core.api');
});

it('allows core HTTP optout only with an explicit headless profile or disabled Forum HTTP', function (): void {
    $headless = app(DefinitionsLoader::class)->compileWith(['chatom.route.core_enabled' => false, 'chatom-forum.http.profile' => 'headless']);
    expect($headless->get(ForumHttpSettings::class)->requiresEndpointGroups())->toBeFalse()
        ->and($headless->plugins->order)->toContain('chatom.forum');
    $disabled = app(DefinitionsLoader::class)->compileWith(['chatom.route.core_enabled' => false, 'chatom.route.disabled_groups' => ['chatom.forum.api']]);
    expect($disabled->plugins->order)->toContain('chatom.forum');
});

it('validates disabled groups against all installed declarations including disabled plugins', function (): void {
    $definitions = app(DefinitionsLoader::class)->compileWith(['chatom.plugins.disabled' => ['chatom.forum'], 'chatom.route.disabled_groups' => ['chatom.forum.api']]);
    expect($definitions->plugins->order)->not->toContain('chatom.forum');
    $groups = array_column($definitions->plugins->routeGroups, null, 'id');
    expect($groups['chatom.forum.api']->enabled)->toBeFalse();
    expect(fn () => app(DefinitionsLoader::class)->compileWith(['chatom.route.disabled_groups' => ['chatom.uninstalled.api']]))
        ->toThrow(InvalidConfigurationException::class, 'HTTP_UNKNOWN_DISABLED_GROUP chatom.uninstalled.api: remove stale');
});

it('rejects an invalid Forum profile and nonboolean core switch', function (): void {
    expect(fn () => app(DefinitionsLoader::class)->compileWith(['chatom-forum.http.profile' => 'custom-typo']))->toThrow(InvalidConfigurationException::class, 'chatom-forum.http.profile');
    expect(fn () => app(DefinitionsLoader::class)->compileWith(['chatom.route.core_enabled' => 'maybe']))->toThrow(InvalidConfigurationException::class, 'chatom.route.core_enabled');
});
