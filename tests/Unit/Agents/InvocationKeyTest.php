<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Agents\Contracts\AgentTrigger;
use Chatom\Agents\Internal\Services\AgentInvocationFactory;
use Chatom\Capabilities\Internal\CapabilityRegistry;
use Chatom\Channels\Data\ChannelId;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageView;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Data\TenantKey;
use Chatom\Spaces\Internal\ScopeResolver;
use Chatom\Spaces\Internal\SpaceRegistry;
use Illuminate\Container\Container;

beforeEach(function (): void {
    $this->previousContainer = Container::getInstance();
    $this->tenants = new class implements TenantContext
    {
        public ?TenantKey $tenant = null;

        public function current(): ?TenantKey
        {
            return $this->tenant;
        }
    };
    $spaces = new SpaceRegistry;
    $definitions = new RuntimeDefinitions([], $spaces, new CapabilityRegistry([]), 'test', [], []);
    $container = new Container;
    Container::setInstance($container);
    $factory = new AgentInvocationFactory(new ScopeResolver($spaces, $definitions, $this->tenants));
    $container->instance(AgentInvocationFactory::class, $factory);
});

afterEach(function (): void {
    Container::setInstance($this->previousContainer);
});

function bindInvocation(AgentTrigger $trigger, string $handlerKey): AgentTrigger
{
    return Container::getInstance()->make(AgentInvocationFactory::class)->bind($trigger, $handlerKey);
}

function invocationTrigger(string $agentId = 'a', string $messageId = 'm-1', string $space = 'default', string $agentType = 'agent'): AgentTrigger
{
    $channel = ChannelId::from('c-1');

    return new AgentTrigger(
        space: SpaceId::from($space),
        channel: $channel,
        message: new MessageView(
            id: MessageId::from($messageId), channel: $channel, sender: ActorRef::of('user', '1'), type: MessageType::Regular,
            status: MessageStatus::Sent, content: MessageDocument::fromPlainText('hi'), body: 'hi', silent: false, replyTo: null, parent: null,
            reactions: [], clientMessageId: null, position: 1, revision: 1, extraData: null, nodes: [], contributions: [], extra: [],
            editedAt: null, createdAt: new DateTimeImmutable('2026-01-01'), updatedAt: new DateTimeImmutable('2026-01-01'),
        ),
        agent: ActorRef::of($agentType, $agentId),
    );
}

it('distinguishes invocation tuples that collide when joined with a delimiter', function (): void {
    $first = bindInvocation(invocationTrigger('a|x', 'y'), 'echo');
    $second = bindInvocation(invocationTrigger('a', 'x|y'), 'echo');

    expect(implode('|', [(string) $first->agent, (string) $first->message->id]))
        ->toBe(implode('|', [(string) $second->agent, (string) $second->message->id]))
        ->and($first->invocationKey())->not->toBe($second->invocationKey());
});

it('requires invocation binding without changing the original trigger', function (): void {
    $original = invocationTrigger();
    $bound = bindInvocation($original, 'echo');
    $key = $bound->invocationKey();
    $rebound = bindInvocation($bound, 'other');

    expect($bound)->not->toBe($original)
        ->and($bound->message)->toBe($original->message)
        ->and($rebound)->not->toBe($bound)
        ->and(bindInvocation($bound, 'echo')->invocationKey())->toBe($key)
        ->and($rebound->invocationKey())->not->toBe($key)
        ->and($bound->invocationKey())->toBe($key)
        ->and(fn () => $original->invocationKey())->toThrow(LogicException::class, 'Invocation is not bound');
});

it('binds an empty handler key without treating it as an unbound invocation', function (): void {
    $trigger = bindInvocation(invocationTrigger(), '');

    expect($trigger->invocationKey())->toMatch('/^[a-f0-9]{64}$/')
        ->and($trigger->invocationKey())->not->toBe(bindInvocation(invocationTrigger(), 'echo')->invocationKey());
});

it('preserves all trigger context when binding an invocation', function (): void {
    $base = invocationTrigger();
    $original = new AgentTrigger($base->space, $base->channel, $base->message, $base->agent, 'direct', 2);
    $bound = bindInvocation($original, 'echo');

    expect($bound->space)->toBe($original->space)
        ->and($bound->channel)->toBe($original->channel)
        ->and($bound->message)->toBe($original->message)
        ->and($bound->agent)->toBe($original->agent)
        ->and($bound->channelType)->toBe('direct')
        ->and($bound->depth)->toBe(2)
        ->and($bound->invocationKey())->toBe(bindInvocation($base, 'echo')->invocationKey());
});

it('keeps an unbound trigger unbound after serialization', function (): void {
    $restored = unserialize(serialize(invocationTrigger()));

    expect($restored)->toBeInstanceOf(AgentTrigger::class)
        ->and(fn () => $restored->invocationKey())->toThrow(LogicException::class, 'Invocation is not bound')
        ->and(bindInvocation($restored, 'echo')->invocationKey())->toBe(bindInvocation(invocationTrigger(), 'echo')->invocationKey());
});

it('hashes the versioned JSON with the canonical tenant segment', function (?string $tenant, string $segment): void {
    $this->tenants->tenant = $tenant === null ? null : TenantKey::from($tenant);
    $trigger = bindInvocation(invocationTrigger('бот', 'm/1'), 'remote/модель');
    $expected = hash('sha256', json_encode([
        'v' => 1,
        'tenant' => $segment,
        'space' => 'default',
        'message' => 'm/1',
        'agent_type' => 'agent',
        'agent_id' => 'бот',
        'handler' => 'remote/модель',
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

    expect($trigger->invocationKey())->toBe($expected);
})->with([
    'central context' => [null, 'central'],
    'plain tenant' => ['acme', 'acme'],
    'tenant named central' => ['central', '~Y2VudHJhbA'],
    'tenant containing a colon' => ['a:b', '~YTpi'],
]);

it('distinguishes each identity component and the central context from a tenant named central', function (): void {
    $keys = [
        bindInvocation(invocationTrigger(), 'echo')->invocationKey(),
        bindInvocation(invocationTrigger(space: 'other'), 'echo')->invocationKey(),
        bindInvocation(invocationTrigger(messageId: 'm-2'), 'echo')->invocationKey(),
        bindInvocation(invocationTrigger(agentType: 'bot'), 'echo')->invocationKey(),
        bindInvocation(invocationTrigger(agentId: 'b'), 'echo')->invocationKey(),
        bindInvocation(invocationTrigger(), 'other')->invocationKey(),
    ];
    $this->tenants->tenant = TenantKey::from('central');
    $keys[] = bindInvocation(invocationTrigger(), 'echo')->invocationKey();

    expect(array_unique($keys))->toHaveCount(count($keys));
});

it('serializes the bound invocation without depending on the worker tenant or container', function (): void {
    $this->tenants->tenant = TenantKey::from('acme');
    $trigger = bindInvocation(invocationTrigger(), 'echo');
    $key = $trigger->invocationKey();
    $serialized = serialize($trigger);
    $this->tenants->tenant = TenantKey::from('globex');
    Container::setInstance(new Container);
    $restored = unserialize($serialized);

    expect($restored)->toBeInstanceOf(AgentTrigger::class)
        ->and($restored->invocationKey())->toBe($key)
        ->and($trigger->invocationKey())->toBe($key);
});
