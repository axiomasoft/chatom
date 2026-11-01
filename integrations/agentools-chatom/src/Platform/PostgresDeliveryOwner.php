<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Platform;

use AgenTools\Chatom\Bridge\BridgeFailure;
use AgenTools\Chatom\Bridge\BridgeKeys;
use AgenTools\Chatom\Bridge\OutgoingDelivery;
use AgenTools\Chatom\Contracts\OwnerDeliveryGate;
use AgenTools\Chatom\Contracts\ResponseAuthority;
use AgenTools\Chatom\Contracts\TenantMapping;
use AgenTools\Chatom\Data\DeliveryIntent;
use AgenTools\Chatom\Data\ResponseIdentity;
use AgenTools\Chatom\Nodes\Shape;
use AgenToolsPlatform\Core\Common\CanonicalHasher;
use AgenToolsPlatform\Core\Common\IdentityKeys;
use AgenToolsPlatform\Core\Common\PayloadHash;
use AgenToolsPlatform\Core\Common\Ref;
use AgenToolsPlatform\Core\Common\TurnId;
use AgenToolsPlatform\Core\Common\UtcInstant;
use AgenToolsPlatform\Core\Security\ExecutionContext;
use AgenToolsPlatform\Postgres\Delivery\DeliveryClaim;
use AgenToolsPlatform\Postgres\Delivery\DeliveryRepository;
use AgenToolsPlatform\Postgres\Delivery\DeliverySubmission;
use AgenToolsPlatform\Postgres\Payloads\FileEncryptedPayloadStore;
use AgenToolsPlatform\Postgres\Payloads\PayloadDescriptor;
use AgenToolsPlatform\Postgres\Payloads\PayloadHandle;
use AgenToolsPlatform\Postgres\Payloads\PayloadRepository;
use AgenToolsPlatform\Postgres\Runtime\SessionBinding;
use AgenToolsPlatform\Postgres\Runtime\SessionRepository;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Spaces\Data\SpaceId;
use Closure;
use Throwable;

/** Real immutable owner persistence and delivery guards. No scheduler or generation loop. */
final readonly class PostgresDeliveryOwner implements OwnerDeliveryGate, ResponseAuthority
{
    /** @param Closure(ResponseIdentity):ExecutionContext $context Current trusted host session mapping. */
    public function __construct(private DeliveryRepository $deliveries, private PayloadRepository $payloads,
        private FileEncryptedPayloadStore $store, private SessionRepository $sessions, private CanonicalHasher $hasher, private Closure $context,
        private ?TenantMapping $tenants = null) {}

    public function persist(DeliveryIntent $intent, PayloadHandle $handle, UtcInstant $expiry): void
    {
        if ($intent->kind !== 'text' || $intent->part !== 'final') {
            throw new BridgeFailure('OWNER_PROFILE_UNSUPPORTED');
        }
        $context = ($this->context)($intent->response);
        $proposal = $this->submission($intent, $context);
        $proposal->payload->assertSame($handle->slot);
        $this->deliveries->openSource($context, $proposal->source, $proposal->sourceRevision);
        $this->payloads->register($context, new PayloadDescriptor($proposal->payload, $proposal->hash,
            'visible-response', 'chatom.delivery', $expiry), $handle);

        if ($this->payloads->status($context, $proposal->payload) !== 'available') {
            throw new BridgeFailure('OWNER_PAYLOAD_UNAVAILABLE');
        }
        $this->store->put($context, $handle, BridgeKeys::encode($intent->export()));
        $this->deliveries->submit($context, $proposal);
    }

    public function assertCurrent(DeliveryIntent $intent, string $fence): void
    {
        try {
            $context = ($this->context)($intent->response);
            $this->deliveries->assertCurrent($context, $this->submission($intent, $context), $fence);
        } catch (Throwable) {
            throw new BridgeFailure('OWNER_DELIVERY_REJECTED');
        }
    }

    public function permits(SpaceId $space, ChannelId $channel, ActorRef $actor, ResponseIdentity $response, MessageDocument $content): bool
    {
        try {
            $context = ($this->context)($response);

            $this->assertBinding($context, $response);

            return $this->deliveries->attests($context, $response->turn, $response->version,
                self::displayHash($space, $channel, $actor, $response, $content));
        } catch (Throwable) {
            return false;
        }
    }

    /** @return Closure():void SQL-only check for the same destination operation, after real host/source preflight. */
    public function prepareCommit(DeliveryIntent $intent, string $fence): Closure
    {
        $context = ($this->context)($intent->response);

        return $this->deliveries->prepareCommit($context, $this->submission($intent, $context), $fence);
    }

    /** Load the saved encrypted response and retry destination delivery without regeneration. */
    public function deliver(ExecutionContext $context, DeliveryClaim $claim, OutgoingDelivery $destination): void
    {
        try {
            $this->deliveries->assertCurrent($context, $claim->submission, $claim->token());
            $bytes = $this->payloads->dereference($context, $claim->submission->payload);
            $intent = DeliveryIntent::restore(Shape::record(json_decode($bytes, true, flags: JSON_THROW_ON_ERROR)));
            $this->deliveries->assertCurrent($context, $this->submission($intent, $context), $claim->token());
            $receipt = $destination->deliver($intent, $claim->token());
        } catch (Throwable) {
            // A destination commit may precede any exception; preserve uncertainty in the real owner store.
            $this->deliveries->settle($context, $claim, 'unknown');

            throw new BridgeFailure('OWNER_DELIVERY_UNKNOWN');
        }
        $this->deliveries->settle($context, $claim, 'success',
            new Ref($context->session->tenant, 'chatom:message:'.$receipt->message->id));
    }

    public function submission(DeliveryIntent $intent, ExecutionContext $context): DeliverySubmission
    {
        $tenant = $context->session->tenant;

        $this->assertBinding($context, $intent->response);

        if (! ($this->tenants?->matches($intent->tenant, $context) ?? $intent->tenant === $tenant->value)) {
            throw new BridgeFailure('OWNER_INPUT_BINDING_INVALID');
        }

        return new DeliverySubmission($intent->key(), new IdentityKeys($this->hasher)->run(new TurnId($tenant, $intent->response->turn)),
            new Ref($tenant, $intent->responseRef), $intent->response->version,
            new Ref($tenant, 'payload:'.hash('sha256', $intent->key())), new PayloadHash('sha-256:'.$intent->hash()),
            new Ref($tenant, 'chatom:destination:'.BridgeKeys::hash(['space' => $intent->space->value, 'channel' => $intent->destination->value])),
            new Ref($tenant, 'chatom:source:'.BridgeKeys::hash(['space' => $intent->input->space->value, 'source' => $intent->input->source->toArray()])),
            $intent->input->revision, $intent->policyRevision,
            self::displayHash($intent->space, $intent->destination, ActorRef::of('agentools', $intent->response->assistant), $intent->response, $intent->content));
    }

    private function assertBinding(ExecutionContext $context, ResponseIdentity $response): void
    {
        $session = $this->sessions->get($context);

        if (! $session instanceof SessionBinding || $context->session->value !== $response->session
            || $session->instance->value !== $response->assistant) {
            throw new BridgeFailure('OWNER_INPUT_BINDING_INVALID');
        }
    }

    private static function displayHash(SpaceId $space, ChannelId $channel, ActorRef $actor, ResponseIdentity $response, MessageDocument $content): PayloadHash
    {
        return new PayloadHash('sha-256:'.BridgeKeys::hash(['v' => 1, 'space' => $space->value, 'channel' => $channel->value,
            'actor' => ['type' => $actor->type, 'id' => $actor->id], 'response' => $response->toArray(), 'content' => $content->toArray()]));
    }
}
