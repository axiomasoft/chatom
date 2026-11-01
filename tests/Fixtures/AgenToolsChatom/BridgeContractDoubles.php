<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\AgenToolsChatom;

use AgenTools\Chatom\Bridge\BridgeFailure;
use AgenTools\Chatom\Bridge\OutgoingDelivery;
use AgenTools\Chatom\Contracts\IncomingInbox;
use AgenTools\Chatom\Contracts\IncomingSelection;
use AgenTools\Chatom\Contracts\OwnerDeliveryGate;
use AgenTools\Chatom\Data\DeliveryIntent;
use AgenTools\Chatom\Data\DestinationReceipt;
use AgenTools\Chatom\Data\InboxAcceptance;
use AgenTools\Chatom\Data\IncomingInput;
use AgenTools\Chatom\Data\IncomingTarget;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Spaces\Data\SpaceId;
use Closure;

require_once __DIR__.'/ContractDoubles.php';

/**
 * EXTERNAL CONTRACT DOUBLE ONLY. Arrays below are NOT durable stores, real owner APIs or concurrency evidence.
 * The candidate Chatom database, receipts, scanner, relay and authorization are always real.
 */
final class BridgeOwnerContractDouble implements IncomingInbox, IncomingSelection, OwnerDeliveryGate
{
    public array $targets = [];

    public array $inputs = [];

    public array $initialTurns = [];

    public array $intents = [];

    public array $intentHashes = [];

    public array $fences = [];

    public array $policyRevisions = [];

    public array $deliveryStates = [];

    public array $receipts = [];

    public array $expiredForTest = [];

    public int $acceptCalls = 0;

    public int $generationCalls = 0;

    public int $gateCalls = 0;

    public bool $unavailable = false;

    public bool $loseInboxAck = false;

    public bool $invalidAck = false;

    public ?Closure $atGate = null;

    public ?Closure $atAccept = null;

    public ?string $expectedTenant = null;

    public function targets(SpaceId $origin, MessageSnapshot $message): array
    {
        return array_map(fn (string $assistant): IncomingTarget => new IncomingTarget($assistant, 'policy-v1'), $this->targets);
    }

    public function accept(IncomingInput $input): InboxAcceptance
    {
        $this->acceptCalls++;
        ($this->atAccept)?->__invoke($input);

        if ($this->unavailable) {
            throw new BridgeFailure('OWNER_UNAVAILABLE');
        }

        if ($input->tenant !== $this->expectedTenant) {
            throw new BridgeFailure('BRIDGE_SCOPE_CHANGED');
        }
        $key = $input->key();
        $existing = $this->inputs[$key] ?? null;

        if ($existing !== null && $existing->hash() !== $input->hash()) {
            throw new BridgeFailure('INPUT_PAYLOAD_CONFLICT');
        }
        // Initial admission, including repeated release/restore, has one Turn per source/assistant.
        // Future versioned edit admissions and invalidation are I4, not simulated as implemented here.
        $semantic = json_encode([$input->tenant, $input->space->value, $input->source->toArray(), $input->target->assistant], JSON_THROW_ON_ERROR);
        $turn = $this->initialTurns[$semantic] ??= 'turn-'.(count($this->initialTurns) + 1);
        $this->inputs[$key] = $input;

        if ($this->loseInboxAck) {
            $this->loseInboxAck = false;

            throw new BridgeFailure('OWNER_ACK_LOST');
        }

        return new InboxAcceptance($key, $this->invalidAck ? str_repeat('0', 64) : $input->hash(), 'inbox-receipt-'.$turn, $turn);
    }

    public function store(DeliveryIntent $intent, string $fence = 'fence-1'): void
    {
        $key = $intent->key();

        if (isset($this->intentHashes[$key]) && $this->intentHashes[$key] !== $intent->hash()) {
            throw new BridgeFailure('DELIVERY_PAYLOAD_CONFLICT');
        }
        $this->intentHashes[$key] = $intent->hash();
        $this->intents[$key] = $intent;
        $this->fences[$key] = $fence;
        $this->policyRevisions[$key] = $intent->policyRevision;
        $this->deliveryStates[$key] ??= 'pending';
    }

    public function generateForTest(DeliveryIntent $intent): void
    {
        // Synthetic owner generation, used only to establish the pre-delivery counter in component scenarios.
        $this->generationCalls++;
        $this->store($intent);
    }

    public function assertCurrent(DeliveryIntent $intent, string $fence): void
    {
        $this->gateCalls++;
        ($this->atGate)?->__invoke($intent, $this->gateCalls);

        if (isset($this->expiredForTest[$intent->key()])) {
            throw new BridgeFailure('OWNER_FENCE_REJECTED');
        }
        $stored = $this->intents[$intent->key()] ?? null;

        if ($this->unavailable || $stored === null) {
            throw new BridgeFailure('OWNER_UNAVAILABLE');
        }

        if ($stored->hash() !== $intent->hash()) {
            throw new BridgeFailure('DELIVERY_PAYLOAD_CONFLICT');
        }

        if ($this->policyRevisions[$intent->key()] !== $intent->policyRevision) {
            throw new BridgeFailure('OWNER_POLICY_CHANGED');
        }

        if (($this->fences[$intent->key()] ?? null) !== $fence
            || in_array($this->deliveryStates[$intent->key()], ['cancelled', 'expired'], true)) {
            throw new BridgeFailure('OWNER_FENCE_REJECTED');
        }
    }

    public function attempt(OutgoingDelivery $adapter, DeliveryIntent $intent, bool $loseAck = false): ?DestinationReceipt
    {
        $key = $intent->key();
        $before = $this->deliveryStates[$key];

        if (in_array($before, ['cancelled', 'expired'], true) || isset($this->expiredForTest[$key])) {
            return null;
        }
        $this->deliveryStates[$key] = 'sending';

        try {
            $receipt = $adapter->deliver($intent, $this->fences[$key]);

            if ($loseAck) {
                // Simulated crash after destination commit, before OWNER receipt commit.
                $this->deliveryStates[$key] = 'unknown';

                return null;
            }
            $this->receipts[$key] = $receipt;
            $this->deliveryStates[$key] = 'delivered';

            return $receipt;
        } catch (BridgeFailure $failure) {
            $this->deliveryStates[$key] = in_array($before, ['delivered', 'unknown'], true) ? $before
                : ($failure->reason === 'DELIVERY_UNKNOWN' ? 'unknown' : 'pending');

            throw $failure;
        }
    }

    /** EXTERNAL component expiry policy fixture: explicit expiry, no invented production TTL. */
    public function expireForTest(string $key): void
    {
        $this->expiredForTest[$key] = true;
        unset($this->intents[$key]); // Drop temporary response payload in this external double only.
        $this->cancel($key); // Preserve delivered/unknown evidence and the existing key tombstone.
    }

    public function cancel(string $key): void
    {
        if (in_array($this->deliveryStates[$key], ['sending', 'unknown'], true)) {
            $this->deliveryStates[$key] = 'unknown';
        } elseif ($this->deliveryStates[$key] !== 'delivered') {
            $this->deliveryStates[$key] = 'cancelled';
        }
        $this->fences[$key] = 'cancelled-fence';
    }
}
