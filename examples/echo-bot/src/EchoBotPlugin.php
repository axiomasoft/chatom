<?php

declare(strict_types=1);

namespace Acme\EchoBot;

use Acme\EchoBot\Schema\BotsSchema;
use Chatom\Agents\Data\AgentDefinition;
use Chatom\Agents\Triggers\MentionTrigger;
use Chatom\Plugins\Contracts\Plugin;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;

final class EchoBotPlugin implements Plugin
{
    public function manifest(): PluginManifest
    {
        return new PluginManifest('acme.echo-bot', 'acme/chatom-echo-bot');
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar->schema(BotsSchema::class)->agent(new AgentDefinition('bot', EchoHandler::class, MentionTrigger::class));
    }
}
