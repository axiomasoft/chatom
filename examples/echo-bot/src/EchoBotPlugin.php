<?php

declare(strict_types=1);

namespace Acme\EchoBot;

use Acme\EchoBot\Schema\BotsSchema;
use Chatom\Agents\Data\AgentDefinition;
use Chatom\Agents\Triggers\MentionTrigger;
use Chatom\Plugins\Contracts\ChatomExtension;
use Chatom\Plugins\Data\SchemaDefinition;
use Chatom\Plugins\PluginRegistrar;
use Packman\Extensions\Concerns\Persistence\OwnsSchema;
use Packman\Extensions\Contracts\Persistence\WithSchema;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest as PackmanPluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar as PackmanPluginRegistrar;

final class EchoBotPlugin implements ChatomExtension, ExtensionPlugin, WithSchema
{
    use OwnsSchema;

    public function manifest(): PackmanPluginManifest
    {
        return new PackmanPluginManifest('acme.echo-bot');
    }

    public function register(PackmanPluginRegistrar $registrar): void {}

    public function contribute(PluginRegistrar $registrar): void
    {
        $registrar->schemaDefinition(new SchemaDefinition('bots', BotsSchema::class))
            ->agent(new AgentDefinition('bot', EchoHandler::class, MentionTrigger::class, handlerKey: 'echo'));
    }

    public function tablePrefix(): string
    {
        return '';
    }

    /** @return list<string> */
    public function tableNouns(): array
    {
        return ['bots'];
    }

    /** @return list<class-string> */
    public function schemaComponents(): array
    {
        return [BotsSchema::class];
    }
}
