<?php

declare(strict_types=1);

use Chatom\Attachments\AttachmentsServiceProvider;
use Chatom\Broadcasting\BroadcastingServiceProvider;
use Chatom\ChatomServiceProvider;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Internal\Services\SectionRegistrar;
use Chatom\Forum\ForumServiceProvider;
use Chatom\Poll\PollServiceProvider;
use Chatom\Presence\PresenceServiceProvider;
use Chatom\Search\SearchServiceProvider;
use Chatom\Tests\TestCase;
use Chatom\VoiceMessage\VoiceMessageServiceProvider;
use Chatom\Webhooks\WebhooksServiceProvider;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\ServiceProvider;

uses(TestCase::class);

it('registers each package publish group commands sections and optimize hooks', function (): void {
    $providers = [
        ChatomServiceProvider::class => ['core', ['config'], 'Chatom\\Configuration\\Internal\\Sections\\', ['Unsafe', 'Route', 'Actors', 'Storage', 'Ids', 'Drivers', 'Presence', 'Wire', 'Pagination', 'ExtraData', 'Migrations', 'Spaces', 'Messages', 'ContentFilters', 'ChannelTypes', 'Operations', 'Plugins', 'Modules', 'Tenancy', 'Http']],
        AttachmentsServiceProvider::class => ['attachments', ['config'], 'Chatom\\Attachments\\Internal\\Sections\\', ['Attachments']],
        WebhooksServiceProvider::class => ['webhooks', ['config'], 'Chatom\\Webhooks\\Internal\\Sections\\', ['Webhooks', 'WebhookStorage', 'EgressProfiles']],
        VoiceMessageServiceProvider::class => ['voice-message', ['config'], 'Chatom\\VoiceMessage\\Internal\\Sections\\', ['VoiceProbe', 'VoiceWaveform']],
        ForumServiceProvider::class => ['forum', ['config'], 'Chatom\\Forum\\Internal\\Sections\\', ['Forum', 'ForumModeration', 'ForumContentLimits']],
        PollServiceProvider::class => ['poll', [], '', []],
        PresenceServiceProvider::class => ['presence', [], '', []],
        SearchServiceProvider::class => ['search', [], '', []],
        BroadcastingServiceProvider::class => ['broadcasting', ['config'], 'Chatom\\Broadcasting\\Internal\\Sections\\', ['Broadcasting']],
    ];
    $expectedGroups = [];
    $expectedSections = [];
    $groups = array_filter(ServiceProvider::publishableGroups(), static fn (string $group): bool => str_starts_with($group, 'chatom'));
    foreach ($providers as $provider => [$package, $kinds, $namespace, $sections]) {
        expect($this->app->getLoadedProviders()[$provider] ?? false)->toBeTrue();
        $prefix = $package === 'core' ? 'chatom-' : "chatom-{$package}-";
        $expected = array_map(static fn (string $kind): string => $prefix.$kind, $kinds);
        $actual = array_values(array_filter($groups, static fn (string $group): bool => ServiceProvider::pathsToPublish($provider, $group) !== []));
        sort($expected);
        sort($actual);
        expect($actual)->toBe($expected);
        array_push($expectedGroups, ...$expected);
        $expected = array_map(static fn (string $section): string => $namespace.$section.'Section', $sections);
        $actual = defined($provider.'::CONFIG_SECTIONS') ? $provider::CONFIG_SECTIONS : [];
        expect($actual)->toBe($expected);
        array_push($expectedSections, ...$expected);
    }
    sort($groups);
    sort($expectedGroups);
    expect(array_values($groups))->toBe($expectedGroups);

    // Core sections are tagged; companion sections reach the loader through the plugin graph.
    $sections = [
        ...array_map(static fn (object $section): string => $section::class, iterator_to_array($this->app->tagged(SectionRegistrar::TAG), false)),
        ...$this->app->make(RuntimeDefinitions::class)->plugins->sections,
    ];
    sort($sections);
    sort($expectedSections);
    expect($sections)->toBe($expectedSections);

    $commands = array_values(array_filter(array_keys(Artisan::all()), static fn (string $name): bool => str_starts_with($name, 'chatom:')));
    sort($commands);
    expect($commands)->toBe([
        'chatom:about', 'chatom:attachments:sweep', 'chatom:clear', 'chatom:doctor',
        'chatom:forum:rerank', 'chatom:install', 'chatom:make-space',
        'chatom:nodes:upgrade', 'chatom:optimize', 'chatom:pipelines', 'chatom:prune', 'chatom:relay', 'chatom:repair',
        'chatom:restore-rehearse', 'chatom:schema:doctor', 'chatom:schema:repair', 'chatom:schema:status', 'chatom:schema:sync',
        'chatom:schema:uninstall', 'chatom:webhooks:egress-profile', 'chatom:webhooks:redrive', 'chatom:webhooks:retry',
    ]);
    expect(array_filter(ServiceProvider::$optimizeCommands, static fn (string $command): bool => str_starts_with($command, 'chatom:')))->toBe(['chatom' => 'chatom:optimize'])
        ->and(array_filter(ServiceProvider::$optimizeClearCommands, static fn (string $command): bool => str_starts_with($command, 'chatom:')))->toBe(['chatom' => 'chatom:clear']);
});
