<?php

declare(strict_types=1);

namespace Acme\EchoBot\Tests\Support;

use Acme\EchoBot\EchoHandler;
use Acme\EchoBot\Schema\BotsSchema;
use Chatom\Agents\Data\AgentDefinition;
use Chatom\Agents\Triggers\MentionTrigger;
use Chatom\Plugins\Contracts\Plugin;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Plugins\Plugins;
use Illuminate\Support\ServiceProvider;

final class AllowBotPlugin implements Plugin
{
    public function manifest(): PluginManifest
    {
        return new PluginManifest('acme.allow-bot', 'acme/chatom-echo-bot');
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar->schema(BotsSchema::class)->agent(new AgentDefinition('bot', EchoHandler::class, MentionTrigger::class, 2, ['bot']));
    }
}

final class AllowBotServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Plugins::add($this->app, AllowBotPlugin::class);
    }
}

final class InvalidAgentPlugin implements Plugin
{
    /** @var list<AgentDefinition> */
    public static array $definitions = [];

    public function manifest(): PluginManifest
    {
        return new PluginManifest('acme.invalid-agent', 'acme/chatom-echo-bot');
    }

    public function register(PluginRegistrar $registrar): void
    {
        foreach (self::$definitions as $definition) {
            $registrar->agent($definition);
        }
    }
}
