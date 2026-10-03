<?php

declare(strict_types=1);

namespace Chatom\Forum;

use Chatom\Attributes\Spi;
use Chatom\Forum\Internal\Schema\ForumSchemaComponent;
use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Plugins\Plugins;
use Illuminate\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * Registers the forum plugin and the Laravel resources of its own config key; every contribution to chatom — config
 * sections, schema, channel type, space, stages, operations, routes, commands — is the plugin's declaration.
 */
#[Spi(kind: Spi::CALL, since: '1.0')]
final class ForumServiceProvider extends ServiceProvider
{
    /**
     * The channel-type name this package owns.
     */
    public const TYPE = ForumPlugin::TYPE;

    public const CONFIG_SECTIONS = ForumPlugin::CONFIG_SECTIONS;

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/chatom-forum.php', 'chatom-forum');
        // The schema component is built from the compiled sections (definitions compile before any container service).
        $this->app->bind(ForumSchemaComponent::class, static fn (Application $app, array $parameters): ForumSchemaComponent => new ForumSchemaComponent($parameters['sections']->get(ForumSettings::class)->space));
        Plugins::add($this->app, ForumPlugin::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/chatom-forum.php' => config_path('chatom-forum.php')], 'chatom-forum-config');
        }
    }
}
