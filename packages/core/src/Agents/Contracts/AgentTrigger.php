<?php

declare(strict_types=1);

namespace Chatom\Agents\Contracts;

use Chatom\Actors\Data\ActorRef;
use Chatom\Agents\Internal\Services\InvocationKeys;
use Chatom\Channels\Data\ChannelId;
use Chatom\Messages\Data\MessageView;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Internal\ScopeResolver;
use LogicException;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class AgentTrigger
{
    /**
     * @param  string  $invocationKey  precomputed digest; empty means the invocation is not bound.
     *                                 First-party code receives it from AgentInvocationFactory. Hosts may omit it.
     */
    public function __construct(
        public SpaceId $space,
        public ChannelId $channel,
        public MessageView $message,
        public ActorRef $agent,
        public string $channelType = 'messaging',
        public int $depth = 0,
        private string $invocationKey = '',
    ) {}

    /**
     * @deprecated 1.0 Host-only container adapter. First-party callers use AgentInvocationFactory. No removal is scheduled; removal cannot precede 2.0 and at least one released 1.x minor.
     */
    public function withInvocation(string $handlerKey): self
    {
        return new self(
            $this->space,
            $this->channel,
            $this->message,
            $this->agent,
            $this->channelType,
            $this->depth,
            InvocationKeys::hash(resolve(ScopeResolver::class)->tenantSegment(), $this, $handlerKey),
        );
    }

    public function invocationKey(): string
    {
        if ($this->invocationKey === '') {
            throw new LogicException('Invocation is not bound');
        }

        return $this->invocationKey;
    }
}
