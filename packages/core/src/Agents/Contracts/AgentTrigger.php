<?php

declare(strict_types=1);

namespace Chatom\Agents\Contracts;

use ArrayObject;
use Chatom\Actors\Data\ActorRef;
use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Channels\Data\ChannelId;
use Chatom\Messages\Data\MessageView;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Internal\ScopeResolver;
use LogicException;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class AgentTrigger
{
    /** @var ArrayObject<string, string> */
    private ArrayObject $invocationBinding;

    public function __construct(
        public SpaceId $space,
        public ChannelId $channel,
        public MessageView $message,
        public ActorRef $agent,
        public string $channelType = 'messaging',
        public int $depth = 0,
    ) {
        $this->invocationBinding = new ArrayObject(['key' => '']);
    }

    public function withInvocation(string $handlerKey): self
    {
        $trigger = new self($this->space, $this->channel, $this->message, $this->agent, $this->channelType, $this->depth);
        $trigger->invocationBinding['key'] = hash('sha256', json_encode([
            'v' => 1,
            'tenant' => resolve(ScopeResolver::class)->tenantSegment(),
            'space' => $this->space->value,
            'message' => (string) $this->message->id,
            'agent_type' => $this->agent->type,
            'agent_id' => $this->agent->id,
            'handler' => $handlerKey,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return $trigger;
    }

    public function invocationKey(): string
    {
        $key = $this->invocationBinding['key'] ?? '';

        if ($key === '') {
            throw new LogicException('Invocation is not bound');
        }

        return $key;
    }
}
