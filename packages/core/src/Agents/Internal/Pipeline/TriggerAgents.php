<?php

declare(strict_types=1);

namespace Chatom\Agents\Internal\Pipeline;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Agents\Contracts\Agent;
use Chatom\Agents\Contracts\AgentTrigger;
use Chatom\Agents\Contracts\TriggerPolicy;
use Chatom\Agents\Data\AgentDefinition;
use Chatom\Agents\Internal\Data\AgentDepth;
use Chatom\Agents\Internal\Jobs\RunAgentHandler;
use Chatom\Agents\Internal\Services\AgentInvocationFactory;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Messages\Pipeline\CompletedMessage;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Support\Internal\Values;
use Chatom\Telemetry\Contracts\SignalRecorder;
use Chatom\Telemetry\Enums\SignalName;
use Illuminate\Contracts\Container\Container;
use Packman\Attributes\Internal;

#[Internal]
final readonly class TriggerAgents implements Stage
{
    public function __construct(
        private PluginContributions $plugins,
        private ChannelRepository $channels,
        private SpaceDefinitions $spaces,
        private Container $container,
        private SignalRecorder $signals,
        private ActorDirectory $actors,
        private AgentInvocationFactory $invocations,
    ) {}

    public function handle(OperationContext $context): void
    {
        $definitions = array_filter(
            $this->plugins->graph()->agents,
            static fn (AgentDefinition $definition): bool => ! $definition->durable,
        );

        // An agent answers what the stream shows: a message withheld at send (pending) triggers none.
        if ($definitions === [] || $context->get(CompletedMessage::class)->message->status->isHiddenFromStream()) {
            return;
        }
        $space = $this->spaces->get($context->space());
        $message = $context->get(CompletedMessage::class)->message;
        $depth = $context->origin() === ActorKind::Agent ? ($message->extraData['chatom.agent.depth'] ?? 0) : 0;
        $depth = is_int($depth) && $depth >= 0 ? $depth : 0;
        $context->put(new AgentDepth($depth));
        $agentTypes = array_keys($definitions);
        $cursor = null;
        do {
            $members = $this->channels->paginateMembersByActorTypes($message->channel->value, $agentTypes, $cursor, 100, $space->getId());
            foreach ($members->items() as $member) {
                $agent = ActorRef::of(Values::string($member->getAttribute('actor_type')), Values::string($member->getAttribute('actor_id')));
                $definition = $definitions[$agent->type] ?? null;

                if ($definition === null || $definition->durable || ($context->origin() === ActorKind::Agent && ! in_array($message->sender->type, $definition->allowedAgentOrigins, true))) {
                    continue;
                }

                if ($depth + 1 > $definition->maxDepth) {
                    $this->signals->count(SignalName::AgentsLoopStopped, 1);

                    continue;
                }
                $actor = $this->actors->resolve($agent);

                if (! $actor instanceof Agent) {
                    continue;
                }
                $trigger = $this->invocations->bind(
                    new AgentTrigger($context->space(), $message->channel, $message, $agent, $context->channelType() ?? 'messaging', $depth),
                    $actor->handlerKey(),
                );
                $policy = Values::makeAs($this->container, $definition->trigger, TriggerPolicy::class);

                if ($policy->shouldTrigger($trigger)) {
                    // This stage already runs after the space commit. A second afterCommit()
                    // waits on whatever transaction is open on another connection.
                    dispatch(new RunAgentHandler($trigger)->beforeCommit());
                }
            }
            $cursor = $members->nextCursor()?->encode();
        } while ($cursor !== null);
    }
}
