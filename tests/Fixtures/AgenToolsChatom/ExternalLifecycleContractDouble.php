<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\AgenToolsChatom;

use AgenTools\Chatom\Bridge\BridgeFailure;
use AgenTools\Chatom\Contracts\SourceInvalidator;
use AgenTools\Chatom\Data\IncomingInput;
use AgenTools\Chatom\Data\InvalidationReceipt;
use AgenTools\Chatom\Data\SourceInvalidation;
use Closure;

/** EXTERNAL OWNER CONTRACT DOUBLE. No claim of AgenTools durability/CAS or real summary/cache cleanup. */
final class ExternalLifecycleContractDouble implements SourceInvalidator
{
    public array $watermarks = [];

    public array $calls = [];

    public bool $loseAck = false;

    public bool $invalidAck = false;

    public bool $unavailable = false;

    public ?Closure $atInvalidate = null;

    /** Explicit serial owner policy fixture, not CAS or real persistence evidence. */
    public function assertOpenForTest(IncomingInput $input, string $phase): void
    {
        $scope = json_encode([$input->tenant, $input->space->value, $input->source->toArray(), 'source']);

        if (isset($this->watermarks[$scope])) {
            throw new BridgeFailure('EXTERNAL_SOURCE_CLOSED_'.$phase);
        }
    }

    public function invalidate(SourceInvalidation $invalidation): InvalidationReceipt
    {
        $this->calls[] = $invalidation;
        ($this->atInvalidate)?->__invoke($invalidation);

        if ($this->unavailable) {
            throw new BridgeFailure('EXTERNAL_OWNER_UNAVAILABLE');
        }
        $scope = json_encode([$invalidation->tenant, $invalidation->space->value, $invalidation->source->toArray(), $invalidation->dependency]);
        $this->watermarks[$scope] = max($this->watermarks[$scope] ?? 0, $invalidation->watermark);

        if ($this->loseAck) {
            $this->loseAck = false;

            throw new BridgeFailure('EXTERNAL_OWNER_ACK_LOST');
        }

        return new InvalidationReceipt($invalidation->key(), $invalidation->hash(), $this->watermarks[$scope],
            ! $this->invalidAck, ! $this->invalidAck, 'external-cleanup:'.$invalidation->key());
    }
}
