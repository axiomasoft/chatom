<?php

declare(strict_types=1);

namespace Acme\EchoBot\Tests\Support;

use Acme\EchoBot\EchoHandler;
use Acme\EchoBot\Schema\BotsSchema;
use Chatom\Agents\Data\AgentDefinition;
use Chatom\Agents\Triggers\MentionTrigger;
use Chatom\Plugins\Contracts\ChatomExtension;
use Chatom\Plugins\Data\SchemaDefinition;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Plugins\Plugins;
use Illuminate\Support\ServiceProvider;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest as PackmanPluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar as PackmanPluginRegistrar;

final class AllowBotPlugin implements ChatomExtension, ExtensionPlugin
{
    public function manifest(): PackmanPluginManifest
    {
        return new PackmanPluginManifest('acme.allow-bot');
    }

    public function register(PackmanPluginRegistrar $registrar): void {}

    public function contribute(PluginRegistrar $registrar): void
    {
        $registrar->schemaDefinition(new SchemaDefinition('bots', BotsSchema::class))
            ->agent(new AgentDefinition('bot', EchoHandler::class, MentionTrigger::class, 2, ['bot'], handlerKey: 'echo'));
    }
}

final class AllowBotServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Plugins::add($this->app, AllowBotPlugin::class);
    }
}

final class InvalidAgentPlugin implements ChatomExtension, ExtensionPlugin
{
    /** @var list<AgentDefinition> */
    public static array $definitions = [];

    public function manifest(): PackmanPluginManifest
    {
        return new PackmanPluginManifest('acme.invalid-agent');
    }

    public function register(PackmanPluginRegistrar $registrar): void {}

    public function contribute(PluginRegistrar $registrar): void
    {
        foreach (self::$definitions as $definition) {
            $registrar->agent($definition);
        }
    }
}
