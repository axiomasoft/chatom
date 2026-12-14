<?php

declare(strict_types=1);

namespace Chatom\Core\Tests\Fixtures;

use Chatom\Agents\Contracts\DurableAgentHandler;
use Chatom\Agents\Contracts\DurableAgentReply;
use Chatom\Agents\Data\AgentDefinition;
use Chatom\Agents\Data\AgentInvocation;
use Chatom\Agents\Triggers\MentionTrigger;
use Chatom\Plugins\Contracts\ChatomExtension;
use Chatom\Plugins\PluginRegistrar;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest as PackmanPluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar as PackmanPluginRegistrar;

final class SecIsolationAgentState
{
    public static int $runs = 0;
}

final readonly class SecIsolationAgentHandler implements DurableAgentHandler
{
    public function handle(AgentInvocation $invocation, DurableAgentReply $reply): void
    {
        SecIsolationAgentState::$runs++;
    }
}

final class SecIsolationAgentPlugin implements ChatomExtension, ExtensionPlugin
{
    public function manifest(): PackmanPluginManifest
    {
        return new PackmanPluginManifest('sec.isolation-agent');
    }

    public function register(PackmanPluginRegistrar $registrar): void {}

    public function contribute(PluginRegistrar $registrar): void
    {
        $registrar->agent(new AgentDefinition(
            actorType: 'sec-agent',
            handler: SecIsolationAgentHandler::class,
            trigger: MentionTrigger::class,
            maxDepth: 2,
            handlerKey: 'sec-agent-handler',
        ));
    }
}
