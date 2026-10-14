<?php

declare(strict_types=1);

namespace Chatom\Agents\Internal\Jobs;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Agents\Contracts\Agent;
use Chatom\Agents\Contracts\AgentHandler;
use Chatom\Agents\Contracts\AgentTrigger;
use Chatom\Agents\Internal\Services\MessageAgentReply;
use Chatom\Messages\Contracts\Messages;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Spaces\Concerns\CapturesTenantContext;
use Chatom\Support\Internal\Values;
use Chatom\Telemetry\Contracts\SignalRecorder;
use Chatom\Telemetry\Enums\SignalName;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

final class RunAgentHandler implements ShouldBeUnique, ShouldQueue
{
    use CapturesTenantContext;
    use Dispatchable;
    use Queueable;

    public int $uniqueFor = 3600;

    public function __construct(public readonly AgentTrigger $trigger)
    {
        $this->afterCommit();
        $this->captureTenantContext();
    }

    public function uniqueId(): string
    {
        return hash('sha256', json_encode([$this->chatomTenant, $this->trigger->space->value, (string) $this->trigger->agent, $this->trigger->message->id->value], JSON_THROW_ON_ERROR));
    }

    public function handle(Container $container, PluginContributions $plugins, ActorDirectory $actors, Messages $messages, SignalRecorder $signals): void
    {
        $this->verifyTenantContext();
        $definition = $plugins->graph()->agents[$this->trigger->agent->type] ?? null;

        if ($definition === null || $actors->kindOf($this->trigger->agent) !== ActorKind::Agent) {
            return;
        }

        if ($this->trigger->depth + 1 > $definition->maxDepth) {
            $signals->count(SignalName::AgentsLoopStopped, 1);

            return;
        }
        $actor = $actors->resolve($this->trigger->agent);
        $handler = Values::makeAs($container, $definition->handler, AgentHandler::class);

        if (! $actor instanceof Agent || $actor->handlerKey() !== $handler->key()) {
            return;
        }
        $handler->handle($this->trigger, new MessageAgentReply($messages, $this->trigger));
    }
}
