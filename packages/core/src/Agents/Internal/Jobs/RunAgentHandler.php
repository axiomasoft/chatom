<?php

declare(strict_types=1);

namespace Chatom\Agents\Internal\Jobs;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Agents\Contracts\Agent;
use Chatom\Agents\Contracts\AgentTrigger;
use Chatom\Agents\Internal\Compatibility\LegacyHostAgentAdapter;
use Chatom\Agents\Testing\AgentJob;
use Chatom\Authorization\Contracts\Authorizer;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Models\Channel;
use Chatom\Members\Data\MemberView;
use Chatom\Members\Exceptions\NotAMemberException;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Contracts\ViewerMessageReader;
use Chatom\Messages\Data\MessageReferenceId;
use Chatom\Messages\Enums\MessageReadVisibility;
use Chatom\Messages\Enums\RejectionCode;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Spaces\Concerns\CapturesTenantContext;
use Chatom\Telemetry\Contracts\SignalRecorder;
use Chatom\Telemetry\Enums\SignalName;
use DateTimeImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Carbon;
use Packman\Attributes\Internal;

#[Internal]
final class RunAgentHandler implements AgentJob, ShouldBeUnique, ShouldQueue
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
        return $this->trigger->invocationKey();
    }

    public function handle(
        Container $container,
        PluginContributions $plugins,
        ActorDirectory $actors,
        Messages $messages,
        SignalRecorder $signals,
        Authorizer $authorizer,
        ChannelRepository $channels,
        ViewerMessageReader $viewerReads,
    ): void {
        $this->verifyTenantContext();
        $definition = $plugins->graph()->agents[$this->trigger->agent->type] ?? null;

        if ($definition === null || $definition->durable || $actors->kindOf($this->trigger->agent) !== ActorKind::Agent) {
            return;
        }

        if ($this->trigger->depth + 1 > $definition->maxDepth) {
            $signals->count(SignalName::AgentsLoopStopped, 1);

            return;
        }
        $actor = $actors->resolve($this->trigger->agent);

        if (! $actor instanceof Agent) {
            return;
        }

        $member = $authorizer->memberOf($this->trigger->channel, $this->trigger->agent, $this->trigger->space);

        if (! $member instanceof MemberView) {
            throw NotAMemberException::forMessage('Agent is no longer an active channel member.');
        }

        if ($member->mutedUntil instanceof DateTimeImmutable && Carbon::instance($member->mutedUntil)->isFuture()) {
            throw new MessageRejectedException(RejectionCode::Muted);
        }

        if (! $authorizer->can($this->trigger->agent, ChannelAction::SendMessage, $this->trigger->channel, $this->trigger->space)) {
            throw new MessageRejectedException(RejectionCode::NotAllowed);
        }

        $channel = $channels->find($this->trigger->channel->value, $this->trigger->space->value);

        if (! $channel instanceof Channel || $channel->archived_at !== null) {
            return;
        }

        $visibility = $viewerReads->visibilityOf(
            $this->trigger->space,
            $this->trigger->agent,
            [new MessageReferenceId($this->trigger->channel, $this->trigger->message->id)],
        )[$this->trigger->message->id->value] ?? MessageReadVisibility::Missing;

        if ($visibility !== MessageReadVisibility::Visible) {
            return;
        }

        new LegacyHostAgentAdapter($container, $messages)->handle($definition, $this->trigger, $actor->handlerKey());
    }
}
