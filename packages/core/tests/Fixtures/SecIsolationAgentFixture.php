<?php

declare(strict_types=1);

namespace Chatom\Core\Tests\Fixtures;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Agents\Contracts\Agent;
use Chatom\Agents\Contracts\DurableAgentHandler;
use Chatom\Agents\Contracts\DurableAgentReply;
use Chatom\Agents\Data\AgentDefinition;
use Chatom\Agents\Data\AgentInvocation;
use Chatom\Agents\Triggers\MentionTrigger;
use Chatom\Plugins\Contracts\ChatomExtension;
use Chatom\Plugins\PluginRegistrar;
use Illuminate\Http\Request;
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

final readonly class SecIsolationActorProvider implements ActorProvider
{
    public function type(): string
    {
        return 'user';
    }

    public function kind(): ActorKind
    {
        return ActorKind::Human;
    }

    public function resolveById(string|int $id): Actor
    {
        return new CoreTestActor((string) $id);
    }

    public function resolveMany(array $ids): array
    {
        $resolved = [];

        foreach ($ids as $id) {
            $resolved[$id] = $this->resolveById($id);
        }

        return $resolved;
    }

    public function fromRequest(Request $request): ?Actor
    {
        $id = $request->header('X-Chatom-Actor');

        return is_string($id) && $id !== '' ? new CoreTestActor($id) : null;
    }

    public function recognizes(Actor $actor): bool
    {
        return $actor instanceof CoreTestActor;
    }
}

final class SecIsolationAgent implements Agent
{
    public function __construct(private readonly string $id) {}

    public function getChatomId(): string|int
    {
        return $this->id;
    }

    public function getChatomName(): string
    {
        return 'Sec Agent';
    }

    public function getChatomAvatar(): ?string
    {
        return null;
    }

    public function handlerKey(): string
    {
        return 'sec-agent-handler';
    }
}

final readonly class SecIsolationAgentProvider implements ActorProvider
{
    public function type(): string
    {
        return 'sec-agent';
    }

    public function kind(): ActorKind
    {
        return ActorKind::Agent;
    }

    public function resolveMany(array $ids): array
    {
        $resolved = [];

        foreach ($ids as $id) {
            $resolved[$id] = new SecIsolationAgent((string) $id);
        }

        return $resolved;
    }

    public function recognizes(Actor $actor): bool
    {
        return $actor instanceof SecIsolationAgent;
    }

    public function fromRequest(Request $request): ?Actor
    {
        return null;
    }
}
