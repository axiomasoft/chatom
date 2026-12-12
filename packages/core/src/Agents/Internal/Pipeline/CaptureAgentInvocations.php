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
use Chatom\Agents\Data\AgentInvocation;
use Chatom\Agents\Data\AgentMessageSnapshot;
use Chatom\Agents\Internal\Services\AgentEligibility;
use Chatom\Agents\Internal\Services\AgentInvocationFactory;
use Chatom\Agents\Internal\Services\InvocationPayload;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Messages\Pipeline\CompletedMessage;
use Chatom\Operations\Internal\Pipeline\Facts\OutboxIntents;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Outbox\Data\DeliverySource;
use Chatom\Outbox\DeliveryWriter;
use Chatom\Outbox\Enums\OutboxEvent;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Support\Internal\Values;
use Illuminate\Contracts\Container\Container;
use Packman\Attributes\Internal;

/** Selected recipients and trigger input commit with message.send; no execution or queue dependency. */
#[Internal]
final readonly class CaptureAgentInvocations
{
    public function __construct(private PluginContributions $plugins, private ChannelRepository $channels,
        private ActorDirectory $actors, private Container $container, private TenantContext $tenants,
        private DeliveryWriter $deliveries, private AgentEligibility $eligibility,
        private AgentInvocationFactory $invocations) {}

    public function record(OperationContext $context): void
    {
        $definitions = array_filter($this->plugins->graph()->agents, static fn (AgentDefinition $definition): bool => $definition->durable);

        if ($definitions === [] || $context->operation() !== 'message.send' || ! $context->has(CompletedMessage::class) || ! $context->has(OutboxIntents::class)) {
            return;
        }
        $message = $context->get(CompletedMessage::class)->message;

        if ($message->status->isHiddenFromStream()) {
            return;
        }
        $source = null;
        foreach ($context->get(OutboxIntents::class)->all() as $intent) {
            if ($intent['event'] === OutboxEvent::MessageCreated) {
                $source = DeliverySource::event($intent['eventId']);

                break;
            }
        }

        if (! $source instanceof DeliverySource) {
            return;
        }
        $depth = $context->origin() === ActorKind::Agent ? ($message->extraData['chatom.agent.depth'] ?? 0) : 0;
        $depth = is_int($depth) && $depth >= 0 ? $depth : 0;
        $agentTypes = array_keys($definitions);
        $cursor = null;
        do {
            $members = $this->channels->paginateMembersByActorTypes($message->channel->value, $agentTypes, $cursor, 100, $context->space()->value);
            foreach ($members->items() as $member) {
                $agent = ActorRef::of(Values::string($member->getAttribute('actor_type')), Values::string($member->getAttribute('actor_id')));
                $definition = $definitions[$agent->type] ?? null;

                if ($definition === null || $depth + 1 > $definition->maxDepth
                    || ($context->origin() === ActorKind::Agent && ! in_array($message->sender->type, $definition->allowedAgentOrigins, true))) {
                    continue;
                }
                $actor = $this->actors->resolve($agent);

                if (! $actor instanceof Agent || $actor->handlerKey() !== $definition->handlerKey) {
                    continue;
                }
                $trigger = $this->invocations->bind(new AgentTrigger($context->space(), $message->channel, $message, $agent, $context->channelType() ?? 'messaging', $depth), $actor->handlerKey());
                $policy = Values::makeAs($this->container, $definition->trigger, TriggerPolicy::class);
                $invocation = new AgentInvocation($this->tenants->current(), $context->space(), $message->channel,
                    new AgentMessageSnapshot($message->id, $message->sender, $message->content, $message->position, $message->revision),
                    $agent, $actor->handlerKey(), $definition->version, $trigger->invocationKey(), $trigger->channelType, $depth);

                if ($policy->shouldTrigger($trigger) && $this->eligibility->refusal($invocation) === null) {
                    $this->deliveries->stage($context->space(), $source, 'core.agent', InvocationPayload::destination($invocation), InvocationPayload::encode($invocation));
                }
            }
            $cursor = $members->nextCursor()?->encode();
        } while ($cursor !== null);
    }
}
