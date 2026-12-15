<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Agents\Data\AgentDefinition;
use Chatom\Audit\Data\AuditId;
use Chatom\Channels\Data\ChannelId;
use Chatom\Diagnostics\Contracts\ConnectionIndependentHealthCheck;
use Chatom\Documents\Contracts\ExtensionHandler;
use Chatom\Documents\Data\ExtensionActionResult;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Data\NodeActionContext;
use Chatom\Documents\Data\NodeActionProjection;
use Chatom\Documents\Data\NodeActionReadContext;
use Chatom\Documents\Data\NodeStateKey;
use Chatom\Documents\Data\NodeStateReference;
use Chatom\Documents\Data\NodeStateSnapshot;
use Chatom\Events\EventId;
use Chatom\Http\EndpointGroups;
use Chatom\Http\RouteContribution;
use Chatom\Http\RouteDependencyProfile;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageReadLockScope;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Outbox\Data\DeliveryId;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Webhooks\Internal\Plugin\WebhookWorkerDoctorSlice;

it('carries explicit durable agent handler versions and key metadata', function (): void {
    $definition = new AgentDefinition('bot', 'Handler', 'Trigger', handlerKey: 'host.bot', version: 2, supportedVersions: [1, 2]);
    expect([$definition->handlerKey, $definition->version, $definition->supportedVersions])->toBe(['host.bot', 2, [1, 2]]);
});

it('lets a host implement the route profile and declare the stable core dependency', function (): void {
    $host = new class implements RouteDependencyProfile
    {
        public function requiresEndpointGroups(): bool
        {
            return true;
        }
    };
    $route = new RouteContribution('host.http', __FILE__, requiresEndpointGroups: $host->requiresEndpointGroups() ? [EndpointGroups::CORE_API] : []);
    expect($route->requiresEndpointGroups)->toBe(['chatom.core.api']);
});

it('keeps the webhook worker doctor available when the database connection fails', function (): void {
    expect(is_subclass_of(WebhookWorkerDoctorSlice::class, ConnectionIndependentHealthCheck::class))->toBeTrue();
});

it('supports readonly replay projection via ExtensionHandler::projectAction and value equality on typed ids', function (): void {
    $handler = new class implements ExtensionHandler
    {
        public function handle(NodeActionContext $context): ExtensionActionResult
        {
            return ExtensionActionResult::unchanged($context->state->data);
        }

        public function projectAction(NodeActionReadContext $context): NodeActionProjection
        {
            return new NodeActionProjection($context->state->data, $context->state->data, ['actor' => $context->actor->id]);
        }
    };

    $channel = ChannelId::from('c-1');
    $messageId = MessageId::from('m-1');
    $now = new DateTimeImmutable('2026-01-01T00:00:00Z');
    $read = new NodeActionReadContext(
        key: new NodeStateKey(SpaceId::from('default'), $messageId, 'acme.counter', 'ext-1'),
        actor: ActorRef::of('user', '1'),
        message: new MessageSnapshot(
            id: $messageId, channel: $channel, sender: ActorRef::of('user', '1'), type: MessageType::Regular,
            status: MessageStatus::Sent, content: MessageDocument::fromPlainText('hi'), body: 'hi', silent: false,
            parent: null, threadRoot: null, replyTo: null, position: 1, revision: 1,
            createdAt: $now, updatedAt: $now, editedAt: null,
        ),
        state: new NodeStateSnapshot(new NodeStateReference($messageId, 'acme.counter', 'ext-1'), 1, ['count' => 3]),
        actionId: 'increment',
        locks: (new ReflectionClass(MessageReadLockScope::class))->newInstanceWithoutConstructor(),
    );
    $projection = $handler->projectAction($read);

    $idA = '0195a000-0000-7000-8000-000000000001';
    $idB = '0195a000-0000-7000-8000-000000000002';

    expect($projection->responseState)->toBe(['count' => 3])
        ->and($projection->sharedData)->toBe(['count' => 3])
        ->and($projection->viewerState)->toBe(['actor' => '1'])
        ->and(DeliveryId::from($idA)->equals(DeliveryId::from($idA)))->toBeTrue()
        ->and(DeliveryId::from($idA)->equals(DeliveryId::from($idB)))->toBeFalse()
        ->and(AuditId::from($idA)->equals(AuditId::from($idA)))->toBeTrue()
        ->and(AuditId::from($idA)->equals(AuditId::from($idB)))->toBeFalse()
        ->and(EventId::from($idA)->equals(EventId::from($idA)))->toBeTrue()
        ->and(EventId::from($idA)->equals(EventId::from($idB)))->toBeFalse();
});
