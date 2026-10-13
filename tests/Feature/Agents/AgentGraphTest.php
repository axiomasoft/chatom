<?php

declare(strict_types=1);

use Acme\EchoBot\EchoBotPlugin;
use Acme\EchoBot\EchoHandler;
use Acme\EchoBot\Tests\Support\InvalidAgentPlugin;
use Chatom\Agents\Contracts\AgentHandler;
use Chatom\Agents\Data\AgentDefinition;
use Chatom\Agents\Triggers\MentionTrigger;
use Chatom\Plugins\Exceptions\InvalidPluginGraphException;
use Chatom\Plugins\Internal\PluginGraphCompiler;

pest()->group('database-free');

require_once __DIR__.'/Support/AgentFixtures.php';

it('rejects duplicate actor types within and across agent plugins', function (): void {
    $definition = new AgentDefinition('bot', EchoHandler::class, MentionTrigger::class);
    InvalidAgentPlugin::$definitions = [$definition, $definition];
    expect(fn () => (new PluginGraphCompiler)->compile([InvalidAgentPlugin::class]))->toThrow(InvalidPluginGraphException::class, 'PLUGIN_DUPLICATE_CONTRIBUTION agent bot');
    InvalidAgentPlugin::$definitions = [$definition];
    expect(fn () => (new PluginGraphCompiler)->compile([InvalidAgentPlugin::class, EchoBotPlugin::class]))->toThrow(InvalidPluginGraphException::class, 'PLUGIN_DUPLICATE_CONTRIBUTION agent bot');
});

it('rejects malformed agent definitions and non-concrete handler classes', function (): void {
    foreach ([
        new AgentDefinition('bot', AgentHandler::class, MentionTrigger::class),
        new AgentDefinition('bot', stdClass::class, MentionTrigger::class),
        new AgentDefinition('bot', EchoHandler::class, stdClass::class),
        new AgentDefinition('bot', EchoHandler::class, MentionTrigger::class, maxDepth: 0),
        new AgentDefinition('Bot', EchoHandler::class, MentionTrigger::class),
    ] as $definition) {
        InvalidAgentPlugin::$definitions = [$definition];
        expect(fn () => (new PluginGraphCompiler)->compile([InvalidAgentPlugin::class]))->toThrow(InvalidPluginGraphException::class);
    }
});
