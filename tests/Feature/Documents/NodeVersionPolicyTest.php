<?php

declare(strict_types=1);

use Acme\Badge\BadgeNode;
use Acme\Badge\StepOne;
use Acme\Badge\StepTwo;
use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Internal\Settings\MessageLimits;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Internal\NodeRegistry;
use Chatom\Documents\Internal\Services\DocumentValidator;
use Chatom\Documents\NodeDefinition;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Internal\Data\EditMessageInput;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Internal\Views\MessageViewMapper;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;

require_once __DIR__.'/../../Fixtures/Documents/BadgeV2Node.php';

/**
 * §Ex-7: the version policy of document nodes, one it() per cell of the table
 * (known current / known older / known newer / unknown × send / edit / read), through the real send and edit
 * operations and the read view. Acme's badge is registered at version 2 (v1 renamed `label` to `title`).
 */
uses(RefreshDatabase::class);

beforeEach(function (): void {
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
    $resolver = new class implements ActorProvider
    {
        use ProvidesTestActorType;

        public function fromRequest(Request $request): ?Actor
        {
            return null;
        }

        public function resolveById(string|int $id): ?Actor
        {
            return policyActor($id);
        }
    };
    ChatomConfig::set('chatom.actors.providers', [$resolver::class]);
    app()->instance($resolver::class, $resolver);
    registerBadge(BadgeNode::definition());
});

function policyActor(string|int $id = '136304e6-b54e-b7f0-ba31-897fcb5d783a'): Actor
{
    return new class($id) implements Actor
    {
        public function __construct(private readonly string|int $id) {}

        public function getChatomId(): string|int
        {
            return $this->id;
        }

        public function getChatomName(): string
        {
            return 'Author '.$this->id;
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

function policyChannel(Actor $sender): Channel
{
    $channel = Channel::query()->create(['type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => (string) $sender->getChatomId()]);
    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(), 'actor_type' => 'user', 'actor_id' => $sender->getChatomId(),
        'channel_role' => MemberRole::Member, 'joined_at' => now(), 'notifications' => true,
    ]);

    return $channel;
}

/** Make `$definition` the registered definition of acme.badge (what a newer or older release of the plugin declares). */
function registerBadge(NodeDefinition $definition): void
{
    app()->instance(NodeRegistry::class, app(NodeRegistry::class)->with($definition));
}

/** The container registry again: acme.badge is no longer registered (plugin disabled). */
function unregisterBadge(): void
{
    app()->forgetInstance(NodeRegistry::class);
}

/** @param  list<array<string, mixed>>  $nodes */
function badgeDocument(array $nodes): MessageDocument
{
    return new MessageDocument(MessageDocument::SCHEMA_VERSION, [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'hi']]], ...$nodes]);
}

/** Store a message carrying `$nodes` while acme.badge is registered as `$registeredAs`, then go back to version 2. */
function storeBadgeMessage(Actor $sender, Channel $channel, array $nodes, ?NodeDefinition $registeredAs = null): Message
{
    registerBadge($registeredAs ?? BadgeNode::definition());
    $message = app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(), sender: $sender, body: '', content: badgeDocument($nodes),
    ));
    registerBadge(BadgeNode::definition());

    return $message->fresh();
}

function sendBadge(Actor $sender, Channel $channel, array $nodes): Message
{
    return app(MessageService::class)->send(new SendMessageInput(channelId: (string) $channel->getKey(), sender: $sender, body: '', content: badgeDocument($nodes)));
}

function editBadge(Message $message, Actor $sender, array $nodes): Message
{
    return app(MessageService::class)->edit($message, EditMessageInput::forMessage($message, '', badgeDocument($nodes)), $sender);
}

function rejectionOf(Closure $action): string
{
    try {
        $action();
    } catch (MessageRejectedException $exception) {
        return $exception->reason()->code();
    }

    return 'accepted';
}

/** Stored attrs: MySQL JSON normalises object key order, so compare them with toBeSameJson. */
function badgeNodeOf(Message $message, int $index = 1): array
{
    return $message->fresh()->content['content'][$index]['attrs'];
}

function viewOf(Message $message): array
{
    $view = app(MessageViewMapper::class)->map($message->fresh(), app(SpaceDefinitions::class)->default());

    return array_map(static fn ($node): array => $node->toArray(), $view->nodes);
}

// ---------------------------------------------------------------------------
// Send
// ---------------------------------------------------------------------------

it('send accepts a known node of the current version', function (): void {
    $sender = policyActor();
    $message = sendBadge($sender, policyChannel($sender), [BadgeNode::node(2)]);

    expect(badgeNodeOf($message))->toBeSameJson(BadgeNode::node(2)['attrs']);
});

it('send rejects a known node of an older version as extension_version_outdated', function (): void {
    $sender = policyActor();
    $channel = policyChannel($sender);

    expect(rejectionOf(fn () => sendBadge($sender, $channel, [BadgeNode::node(1)])))->toBe('content_invalid:extension_version_outdated:acme.badge:1')
        ->and(Message::query()->count())->toBe(0);
});

it('send rejects a known node of a newer version as extension_version_unsupported', function (): void {
    $sender = policyActor();
    $channel = policyChannel($sender);

    expect(rejectionOf(fn () => sendBadge($sender, $channel, [BadgeNode::node(3)])))->toBe('content_invalid:extension_version_unsupported:acme.badge:3')
        ->and(Message::query()->count())->toBe(0);
});

it('send rejects an unknown slug as extension_not_registered', function (): void {
    $sender = policyActor();
    $channel = policyChannel($sender);
    unregisterBadge();

    expect(rejectionOf(fn () => sendBadge($sender, $channel, [BadgeNode::node(2)])))->toBe('content_invalid:extension_not_registered:acme.badge');
});

// ---------------------------------------------------------------------------
// Edit
// ---------------------------------------------------------------------------

it('edit accepts a known node of the current version unchanged', function (): void {
    $sender = policyActor();
    $message = storeBadgeMessage($sender, policyChannel($sender), [BadgeNode::node(2)]);

    editBadge($message, $sender, [BadgeNode::node(2)]);

    expect(badgeNodeOf($message))->toBeSameJson(BadgeNode::node(2)['attrs']);
});

it('edit upgrades a known node of an older version through its chain and persists the upgraded one', function (): void {
    $sender = policyActor();
    $message = storeBadgeMessage($sender, policyChannel($sender), [BadgeNode::node(1)], NodeDefinition::make('acme.badge'));
    expect(badgeNodeOf($message)['data'])->toBe(['label' => 'Gold']);

    editBadge($message, $sender, [BadgeNode::node(1)]);

    expect(badgeNodeOf($message))->toBeSameJson(BadgeNode::node(2)['attrs'])
        ->and(badgeNodeOf($message)['version'])->toBe(2);
});

it('edit rejects an upgraded node whose data the current payload refuses', function (): void {
    $sender = policyActor();
    $message = storeBadgeMessage($sender, policyChannel($sender), [BadgeNode::node(1)], NodeDefinition::make('acme.badge'));

    expect(rejectionOf(fn () => editBadge($message, $sender, [BadgeNode::node(1, 'badge-1', str_repeat('x', 41))])))->toBe('content_invalid:extension_payload_invalid:acme.badge:title')
        ->and(badgeNodeOf($message)['version'])->toBe(1);
});

it('edit rejects a known node of a newer version as extension_version_unsupported', function (): void {
    $sender = policyActor();
    $message = storeBadgeMessage($sender, policyChannel($sender), [BadgeNode::node(2)]);

    expect(rejectionOf(fn () => editBadge($message, $sender, [BadgeNode::node(3)])))->toBe('content_invalid:extension_version_unsupported:acme.badge:3');
});

it('edit keeps an unknown node that is carried back unchanged, byte for byte', function (): void {
    $sender = policyActor();
    $message = storeBadgeMessage($sender, policyChannel($sender), [BadgeNode::node(2)]);
    $stored = badgeNodeOf($message);
    unregisterBadge();

    editBadge($message, $sender, [BadgeNode::node(2)]);

    expect(badgeNodeOf($message))->toBe($stored);
});

it('edit rejects an unknown node whose attrs were modified as extension_unknown_modified', function (): void {
    $sender = policyActor();
    $message = storeBadgeMessage($sender, policyChannel($sender), [BadgeNode::node(2)]);
    unregisterBadge();

    expect(rejectionOf(fn () => editBadge($message, $sender, [BadgeNode::node(2, 'badge-1', 'Platinum')])))->toBe('content_invalid:extension_unknown_modified:acme.badge')
        ->and(badgeNodeOf($message)['data'])->toBe(['title' => 'Gold']);
});

it('edit rejects an unknown node that the stored document did not carry', function (): void {
    $sender = policyActor();
    $message = storeBadgeMessage($sender, policyChannel($sender), [BadgeNode::node(2)]);
    unregisterBadge();

    expect(rejectionOf(fn () => editBadge($message, $sender, [BadgeNode::node(2), BadgeNode::node(2, 'badge-2')])))->toBe('content_invalid:extension_unknown_modified:acme.badge');
});

it('compares an unknown node with the stored one regardless of key order, which jsonb does not keep', function (): void {
    $validator = new DocumentValidator(limits: app(MessageLimits::class), nodes: new NodeRegistry(['acme.other' => NodeDefinition::make('acme.other')]));
    $stored = badgeDocument([BadgeNode::node(2)]);
    $reordered = badgeDocument([['attrs' => array_reverse(BadgeNode::node(2)['attrs'], true), 'type' => 'extension']]);

    expect($validator->validateEdit($reordered, $stored))->toBe($reordered)
        ->and(rejectionOf(fn () => $validator->validateEdit($reordered, badgeDocument([]))))->toBe('content_invalid:extension_unknown_modified:acme.badge');
});

// ---------------------------------------------------------------------------
// Read
// ---------------------------------------------------------------------------

it('read shows a known node of the current version as it is', function (): void {
    $sender = policyActor();
    $message = storeBadgeMessage($sender, policyChannel($sender), [BadgeNode::node(2)]);

    expect(viewOf($message))->toBe([[
        'type' => 'acme.badge', 'version' => 2, 'instanceId' => 'badge-1', 'fallbackText' => '[badge] Gold',
        'data' => ['title' => 'Gold'], 'status' => 'ok', 'reason' => null,
    ]]);
});

it('read upgrades a known node of an older version lazily and leaves the stored data untouched', function (): void {
    $sender = policyActor();
    $message = storeBadgeMessage($sender, policyChannel($sender), [BadgeNode::node(1)], NodeDefinition::make('acme.badge'));

    expect(viewOf($message))->toBe([[
        'type' => 'acme.badge', 'version' => 2, 'instanceId' => 'badge-1', 'fallbackText' => '[badge] Gold',
        'data' => ['title' => 'Gold'], 'status' => 'ok', 'reason' => null,
    ]])
        ->and(badgeNodeOf($message))->toBeSameJson(BadgeNode::node(1)['attrs']);
});

it('read shows a known node of a newer version as unknown with reason future_version', function (): void {
    $sender = policyActor();
    $message = storeBadgeMessage($sender, policyChannel($sender), [BadgeNode::node(3)], NodeDefinition::make('acme.badge')->version(3)->upgraders(StepOne::class, StepTwo::class));

    expect(viewOf($message))->toBe([[
        'type' => 'acme.badge', 'version' => 3, 'instanceId' => 'badge-1', 'fallbackText' => '[badge] Gold',
        'data' => ['title' => 'Gold'], 'status' => 'unknown', 'reason' => 'future_version',
    ]]);
});

it('read shows an unknown slug as unknown with reason unregistered, keeping its data and fallback text', function (): void {
    $sender = policyActor();
    $message = storeBadgeMessage($sender, policyChannel($sender), [BadgeNode::node(2)]);
    unregisterBadge();

    expect(viewOf($message))->toBe([[
        'type' => 'acme.badge', 'version' => 2, 'instanceId' => 'badge-1', 'fallbackText' => '[badge] Gold',
        'data' => ['title' => 'Gold'], 'status' => 'unknown', 'reason' => 'unregistered',
    ]]);
});
