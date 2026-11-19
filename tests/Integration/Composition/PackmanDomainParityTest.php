<?php

declare(strict_types=1);

use Chatom\Attachments\AttachmentsPlugin;
use Chatom\Attachments\Panels\AttachmentsPanelProvider;
use Chatom\ChatomServiceProvider;
use Chatom\Configuration\Internal\Services\DefinitionsLoader;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Internal\NodeRegistry;
use Chatom\Forum\ForumPlugin;
use Chatom\Forum\Panels\ForumPanelProvider;
use Chatom\Panels\ChatomPanelProvider;
use Chatom\Plugins\ChatomCorePlugin;
use Chatom\Plugins\Exceptions\InvalidPluginGraphException;
use Chatom\Poll\Panels\PollPanelProvider;
use Chatom\Poll\PollPlugin;
use Chatom\Poll\PollServiceProvider;
use Chatom\Spaces\ChatSpaceProvider;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Exceptions\UnknownSpaceConnectionException;
use Chatom\Spaces\Space;
use Chatom\Tests\Support\Bootstrap\HostApplication;
use Chatom\VoiceMessage\Panels\VoiceMessagePanelProvider;
use Chatom\VoiceMessage\VoiceMessagePlugin;
use Chatom\Webhooks\Panels\WebhooksPanelProvider;
use Chatom\Webhooks\WebhooksPlugin;
use Illuminate\Container\Container;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Facade;
use Packman\Context\Contracts\ContextScopeInterface;
use Packman\Extensions\ExtensionInspector;
use Packman\Panels\Contracts\Registry\PanelCatalogue;
use Packman\Panels\Contracts\Registry\PanelRegistry;
use Packman\Panels\Data\Panel\PanelContext;
use Packman\Panels\Data\Panel\PanelReference;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Contracts\Registry\PluginActivationGate;
use Packman\Plugins\Contracts\Registry\PluginInspector;
use Packman\Plugins\Data\Plugin\PluginManifest;
use Packman\Plugins\Laravel\ExtensionRegistrar;
use Packman\Plugins\Laravel\PluginRegistrar;
use Packman\Schema\Contracts\Compiler\SchemaOwnership;
use Packman\Schema\Contracts\Migration\SchemaSets;

pest()->group('database-free');

it('resolves PluginInspector followed by SchemaOwnership across all 6 domain providers without noun owner conflicts', function (): void {
    $inspector = app(PluginInspector::class);
    $ownership = app(SchemaOwnership::class);

    $describedIds = array_map(
        static fn ($description): string => $description->id,
        $inspector->describe(),
    );

    expect($describedIds)->toContain(
        'chatom.core',
        'chatom.attachments',
        'chatom.forum',
        'chatom.poll',
        'chatom.voice-message',
        'chatom.webhooks',
    );

    expect($ownership->ownerOf('channels'))->toBe('chatom.core')
        ->and($ownership->ownerOf('messages'))->toBe('chatom.core')
        ->and($ownership->ownerOf('attachments'))->toBe('chatom.attachments')
        ->and($ownership->ownerOf('topics'))->toBe('chatom.forum')
        ->and($ownership->ownerOf('polls'))->toBe('chatom.poll')
        ->and($ownership->ownerOf('webhook_endpoints'))->toBe('chatom.webhooks');
});

it('synchronizes disabled plugin state between chatom.plugins.disabled and Packman PluginInspector', function (): void {
    app()->instance(PluginActivationGate::class, new class implements PluginActivationGate
    {
        public function isEnabled(string $pluginId): bool
        {
            return true;
        }
    });
    ChatomConfig::override([
        'chatom.plugins.disabled' => ['chatom.attachments'],
        // Forum does not require attachments unless the host enables the attachments feature; keep default forum clean.
        'chatom-forum.features' => ['attachments' => false],
    ]);

    $gate = ExtensionRegistrar::activationGateFor(app());
    $definitions = app(RuntimeDefinitions::class);
    $describedIds = array_map(
        static fn ($description): string => $description->id,
        app(PluginInspector::class)->describe(),
    );

    expect($gate->isEnabled('chatom.attachments'))->toBeFalse()
        ->and($definitions->plugins->disabled)->toContain('chatom.attachments')
        ->and($definitions->plugins->order)->not->toContain('chatom.attachments')
        ->and($describedIds)->not->toContain('chatom.attachments')
        ->and($describedIds)->toContain('chatom.core', 'chatom.poll', 'chatom.webhooks');

    ChatomConfig::override([
        'chatom.plugins.disabled' => [],
        'packman.disabled_plugins' => ['chatom.poll'],
    ]);

    $recompiled = app(RuntimeDefinitions::class);
    $recompiledDescribed = array_map(
        static fn ($description): string => $description->id,
        app(PluginInspector::class)->describe(),
    );
    expect($recompiled->plugins->disabled)->toContain('chatom.poll')
        ->and($recompiled->plugins->order)->not->toContain('chatom.poll')
        ->and($recompiledDescribed)->not->toContain('chatom.poll');
});

it('validates numeric and boolean environment string overrides cleanly via packman:config:validate', function (): void {
    ChatomConfig::override([
        'chatom-webhooks.timeout' => '10',
        'chatom-webhooks.lease_seconds' => '45',
        'chatom-webhooks.max_attempts' => '5',
        'chatom-webhooks.backoff' => ['10', '30', '60'],
        'chatom-attachments.max_size' => ['default' => '1048576'],
        'chatom-forum.moderation.default_trust_level' => '50',
        'chatom-voice-message.probe.timeout_seconds' => '12.5',
        'chatom-voice-message.waveform.peaks' => '64',
    ]);

    $exit = Artisan::call('packman:config:validate');

    expect($exit)->toBe(0);
});

it('exposes ForumSchemaSets and configured custom space migration directories through Packman SchemaSets', function (): void {
    $tempDir = sys_get_temp_dir().'/chatom-space-sets-'.bin2hex(random_bytes(6));
    $files = new Filesystem;
    $files->ensureDirectoryExists($tempDir.'/crm_support');

    try {
        ChatomConfig::override([
            'chatom.migrations.path' => $tempDir,
            'chatom.spaces' => [PackmanParityCustomSpaceProvider::class],
        ]);
        app()->forgetInstance(SchemaSets::class);

        $setIds = array_map(
            static fn ($set): string => $set->id(),
            app(SchemaSets::class)->all(),
        );

        expect($setIds)->toContain(
            'axiomasoft/chatom:core',
            'axiomasoft/chatom-attachments:attachments',
            'axiomasoft/chatom-forum:forum',
            'axiomasoft/chatom-poll:poll',
            'axiomasoft/chatom-webhooks:webhooks',
            'axiomasoft/chatom:spaces',
            'axiomasoft/chatom:space-crm-support',
        );
    } finally {
        $files->deleteDirectory($tempDir);
    }
});

it('exposes headless PanelProviders across all 6 domain plugins and resolves all 6 panels and descriptors', function (): void {
    $expected = [
        [ChatomCorePlugin::class, ChatomPanelProvider::class, 'chatom', 'chatom.core'],
        [AttachmentsPlugin::class, AttachmentsPanelProvider::class, 'chatom-attachments', 'chatom.attachments'],
        [ForumPlugin::class, ForumPanelProvider::class, 'chatom-forum', 'chatom.forum'],
        [PollPlugin::class, PollPanelProvider::class, 'chatom-poll', 'chatom.poll'],
        [VoiceMessagePlugin::class, VoiceMessagePanelProvider::class, 'chatom-voice-message', 'chatom.voice-message'],
        [WebhooksPlugin::class, WebhooksPanelProvider::class, 'chatom-webhooks', 'chatom.webhooks'],
    ];

    $registry = app(PanelRegistry::class);
    $catalogue = app(PanelCatalogue::class);
    $scope = new class implements ContextScopeInterface
    {
        public function id(): string
        {
            return 'global';
        }
    };
    $userContext = new PanelContext(tenant: $scope, actorKind: 'user', actorId: 'actor-1');
    $guestContext = new PanelContext(tenant: $scope, actorKind: 'guest', actorId: null);

    foreach ($expected as [$pluginClass, $providerClass, $panelId, $providerKey]) {
        $plugin = new $pluginClass;
        $profile = ExtensionInspector::inspect($plugin);

        expect($profile->panelProviders)->toBe([$providerClass])
            ->and($plugin->panelProviders())->toBe([$providerClass]);

        $panel = $registry->get($panelId);
        expect($panel->id())->toBe($panelId)
            ->and($panel->slots())->not->toBeEmpty();

        $provider = app($providerClass);
        $descriptor = $provider->descriptor();
        expect($descriptor->version)->toBe('panel/1')
            ->and($descriptor->key)->toBe($providerKey)
            ->and($descriptor->supportedActions)->not->toBeEmpty();

        $reference = new PanelReference(providerKey: $providerKey, panelId: $panelId, parent: null);
        expect($catalogue->access($userContext, $reference)->view)->toBeTrue()
            ->and($catalogue->access($guestContext, $reference)->view)->toBeFalse();
    }
});

it('keeps a product-local disable strict and requires Chatom core', function (): void {
    $loader = app(DefinitionsLoader::class);
    expect(fn () => $loader->compileWith(['chatom.plugins.disabled' => ['host.other']]))
        ->toThrow(InvalidPluginGraphException::class, 'PLUGIN_UNKNOWN_DISABLED host.other')
        ->and(fn () => $loader->compileWith(['packman.disabled_plugins' => ['chatom.core']]))
        ->toThrow(InvalidPluginGraphException::class, 'Chatom requires chatom.core');
});

it('keeps poll operations, descriptors, commands and migration selection isolated across live hosts', function (): void {
    $fixture = HostApplication::create('packman-scope-'.getmypid(), true, HostApplication::PACKAGE_IDS);
    $boot = static function (bool $enabled) use ($fixture): Application {
        $app = require $fixture->base.'/bootstrap/app.php';
        ExtensionRegistrar::builtInFor($app, PackmanParityHostPlugin::class);
        $app->afterBootstrapping(LoadConfiguration::class, static function (Application $app) use ($enabled): void {
            $config = $app->make('config');
            $config->set('auth.providers.users.model', User::class);
            $config->set('database.connections', []);
            $config->set('packman.panels.provider_tag', 'host.panels');
            $config->set('packman.disabled_plugins', $enabled ? ['host.other'] : ['host.other', 'chatom.poll', 'chatom.webhooks']);
            $config->set('packman.schema.auto_load_migrations', $enabled);
        });
        $app->make(Kernel::class)->bootstrap();

        return $app;
    };

    try {
        $first = $boot(true);
        $second = $boot(false);
        foreach ([$first, $second, $first] as $app) {
            $enabled = $app === $first;
            $app->register(ChatomServiceProvider::class, true);
            $app->register(PollServiceProvider::class, true);
            $app->make(PanelCatalogue::class);
            $descriptors = array_map(static fn ($panel): string => $panel->descriptor()->key, iterator_to_array($app->tagged('host.panels')));
            $nodes = $app->make(NodeRegistry::class);
            $paths = array_filter($app->make('migrator')->paths(), static fn (string $path): bool => str_contains($path, '/chatom/'));
            $commands = $app->make(Kernel::class)->all();
            $sets = array_column($app->make(SchemaSets::class)->all(), 'package');

            expect(array_values(array_intersect($descriptors, ['chatom.poll'])))->toBe($enabled ? ['chatom.poll'] : [])
                ->and(in_array('axiomasoft/chatom-poll', $sets, true))->toBe($enabled)
                ->and(isset($commands['chatom:webhooks:list']))->toBe($enabled)
                ->and($nodes->has('chatom.poll'))->toBe($enabled)
                ->and($paths !== [])->toBe($enabled);
            if ($enabled) {
                $options = [['id' => 'yes', 'label' => 'Yes'], ['id' => 'no', 'label' => 'No']];
                $payload = $nodes->decode($nodes->get('chatom.poll'), ['question' => 'Continue?', 'options' => $options]);
                expect($payload->optionIds())->toBe(['yes', 'no']);
            }
            expect(fn () => $app->make(SpaceTransactions::class)->connection(SpaceId::from('default')))
                ->toThrow(UnknownSpaceConnectionException::class)
                ->and($app->make('db')->getConnections())->toBe([]);
        }
    } finally {
        Container::setInstance($this->app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->app);
        (new Filesystem)->deleteDirectory($fixture->base);
    }
});

final class PackmanParityHostPlugin implements ExtensionPlugin
{
    public function manifest(): PluginManifest
    {
        return new PluginManifest('host.other', '1.0.0');
    }

    public function register(PluginRegistrar $registrar): void {}
}

final class PackmanParityCustomSpaceProvider extends ChatSpaceProvider
{
    public function space(Space $space): Space
    {
        return $space->id('crm_support')->tablePrefix('crm_support_chat')->channelType('messaging');
    }
}
